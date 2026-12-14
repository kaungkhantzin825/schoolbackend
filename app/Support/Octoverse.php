<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Client for the Octoverse payment gateway (Myanmar Payment Solution Services).
 *
 * Request bodies are JWT (HS256, signed with the merchant Secret Key);
 * payer details and every payment result are AES-128-ECB with the Data Key.
 * The keys come from config('acvr.octoverse') — never from the client.
 */
class Octoverse
{
    /** Gateway codes after which the invoice can no longer be paid. */
    public const FINAL_FAILURES = ['0007', '0009', '0011', '0024', '0025', '0027', '0028', '0032', '0039'];

    public static function configured(): bool
    {
        $c = config('acvr.octoverse');

        return !empty($c['merchant_id']) && !empty($c['secret_key']) && !empty($c['data_key']);
    }

    public static function merchantId(): string
    {
        return (string) config('acvr.octoverse.merchant_id');
    }

    // ── Crypto ───────────────────────────────────────────────────────────

    public static function jwtEncode(array $payload): string
    {
        $header = self::b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::b64url(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $sig = self::b64url(hash_hmac('sha256', "$header.$body", self::secret(), true));

        return "$header.$body.$sig";
    }

    /**
     * Decode a JWT the gateway returned. Its signature is checked; a mismatch
     * is logged and the token refused.
     */
    public static function jwtDecode(string $jwt): array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed token from payment gateway.');
        }

        [$header, $body, $sig] = $parts;
        $expected = self::b64url(hash_hmac('sha256', "$header.$body", self::secret(), true));

        if (!hash_equals($expected, $sig)) {
            Log::warning('Octoverse: token signature mismatch');
            throw new RuntimeException('Payment gateway token could not be verified.');
        }

        $data = json_decode(self::b64urlDecode($body), true);
        if (!is_array($data)) {
            throw new RuntimeException('Unreadable token from payment gateway.');
        }

        return $data;
    }

    public static function encrypt(array $data): string
    {
        $out = openssl_encrypt(
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'aes-128-ecb',
            self::dataKey(),
            OPENSSL_RAW_DATA
        );

        if ($out === false) {
            throw new RuntimeException('Could not encrypt payment data.');
        }

        return base64_encode($out);
    }

    /** Decrypt an AES payload from the gateway; null when it is not ours. */
    public static function decrypt(?string $cipher): ?array
    {
        if (!is_string($cipher) || $cipher === '') {
            return null;
        }

        // Base64 sometimes arrives with line breaks or spaces.
        $raw = base64_decode(preg_replace('/\s+/', '', $cipher), true);
        if ($raw === false) {
            return null;
        }

        $plain = openssl_decrypt($raw, 'aes-128-ecb', self::dataKey(), OPENSSL_RAW_DATA);
        if ($plain === false) {
            return null;
        }

        $data = json_decode($plain, true);

        return is_array($data) ? $data : null;
    }

    // ── API calls ────────────────────────────────────────────────────────

    /**
     * Open a payment at the gateway. Returns the decoded token payload:
     * paymenturl (hosted page) and/or paymentToken + accessToken (direct API,
     * valid 15 minutes).
     */
    public static function requestToken(string $invoiceNo, int $amount, string $frontendUrl, string $backendUrl, array $extra = []): array
    {
        $payload = array_merge([
            'merchantID' => self::merchantId(),
            'invoiceNo' => $invoiceNo,
            'amount' => (string) $amount,
            'currencyCode' => config('acvr.octoverse.currency', 'MMK'),
            'frontendUrl' => $frontendUrl,
            'backendUrl' => $backendUrl,
        ], $extra);

        $res = self::post('/auth/token', ['payData' => self::jwtEncode($payload)]);

        if (!is_string($res['data'] ?? null)) {
            throw new RuntimeException('Payment gateway returned no token.');
        }

        return self::jwtDecode($res['data']);
    }

    /** Payment methods this merchant is subscribed to, flattened. */
    public static function paymentList(string $accessToken, string $paymentToken): array
    {
        $res = self::post('/getAvailablePaymentsList', ['paymentToken' => $paymentToken], $accessToken);

        $methods = [];
        foreach (($res['data']['paymentList'] ?? []) as $group) {
            foreach (($group['payments'] ?? []) as $p) {
                if (empty($p['paymentCode'])) {
                    continue;
                }
                $inputs = array_keys((array) ($p['input'] ?? []));
                $methods[] = [
                    'code' => (string) $p['paymentCode'],
                    'name' => (string) ($p['paymentName'] ?? $p['paymentCode']),
                    'logo' => isset($p['logo']) ? (string) $p['logo'] : null,
                    'type' => (string) ($group['paymentType'] ?? ''),
                    'needs_phone' => in_array('phoneNo', $inputs, true),
                ];
            }
        }

        return $methods;
    }

    /**
     * Start one method. The gateway answers with redirectUrl (web), qrImg
     * (QR), deeplink (CB/KBZ/A+ PIN) or a text message (push to the wallet).
     */
    public static function doPay(string $accessToken, string $paymentToken, string $paymentCode, array $payer): array
    {
        $res = self::post('/dopay', [
            'paymentCode' => $paymentCode,
            'paymentToken' => $paymentToken,
            'payData' => self::encrypt($payer),
        ], $accessToken);

        $data = $res['data'] ?? null;

        if (is_array($data)) {
            return array_filter([
                'redirect_url' => $data['redirectUrl'] ?? null,
                'qr_img' => $data['qrImg'] ?? null,
                'deeplink' => $data['deeplink'] ?? null,
                'message' => isset($data['message']) ? (string) $data['message'] : null,
            ]);
        }

        return ['message' => is_string($data) && $data !== ''
            ? $data
            : 'A payment request was sent to your wallet app. Open it and confirm the payment.'];
    }

    /** Ask the gateway for an invoice's result; null when it has none yet. */
    public static function inquiry(string $invoiceNo): ?array
    {
        $res = self::post('/auth/paymentInQuery', [
            'payData' => self::jwtEncode(['merchantID' => self::merchantId(), 'invoiceNo' => $invoiceNo]),
        ], null, false);

        if (($res['respCode'] ?? null) !== '0000') {
            return null;
        }

        return self::decrypt(is_string($res['data'] ?? null) ? $res['data'] : null);
    }

    // ── Internals ────────────────────────────────────────────────────────

    private static function post(string $path, array $body, ?string $bearer = null, bool $requireSuccess = true): array
    {
        $url = config('acvr.octoverse.base_url') . $path;

        $req = Http::acceptJson()
            ->asJson()
            ->timeout((int) config('acvr.octoverse.timeout', 25));

        if ($bearer) {
            $req = $req->withToken($bearer);
        }

        try {
            $response = $req->post($url, $body);
        } catch (\Throwable $e) {
            Log::error('Octoverse unreachable', ['path' => $path, 'error' => $e->getMessage()]);
            throw new RuntimeException('The payment gateway is not reachable right now. Please try again shortly.');
        }

        $json = $response->json();
        if (!is_array($json)) {
            Log::error('Octoverse bad response', ['path' => $path, 'status' => $response->status()]);
            throw new RuntimeException('The payment gateway returned an unexpected response.');
        }

        if ($requireSuccess && ($json['respCode'] ?? null) !== '0000') {
            Log::warning('Octoverse refused', [
                'path' => $path,
                'respCode' => $json['respCode'] ?? null,
                'respMsg' => $json['respMsg'] ?? null,
            ]);
            throw new GatewayRefused(
                (string) ($json['respMsg'] ?? 'Payment gateway refused the request.'),
                (string) ($json['respCode'] ?? '')
            );
        }

        return $json;
    }

    private static function secret(): string
    {
        return (string) config('acvr.octoverse.secret_key');
    }

    private static function dataKey(): string
    {
        return (string) config('acvr.octoverse.data_key');
    }

    private static function b64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    }
}
