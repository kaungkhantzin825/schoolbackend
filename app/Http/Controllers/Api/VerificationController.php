<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\UploadSafety;
use App\Models\Student;
use App\Models\VerificationLog;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class VerificationController extends Controller
{
    /**
     * "Contains" pattern for LIKE, with the user's own % _ \ escaped.
     *
     * Unescaped, a verifier who typed `%` for name, father and degree matched
     * EVERY graduate of that year and got back a real person's NRC and date of
     * birth — a way to dump the registry one paid check at a time.
     */
    private static function contains(?string $value): string
    {
        return '%' . addcslashes((string) $value, '\\%_') . '%';
    }

    /** Verifiers pay by card for each check; staff verify as part of their job. */
    public static function requiresPayment(?User $user): bool
    {
        return $user !== null && $user->role === 'verifier';
    }

    /** Graduates of the current year and the two before get an instant answer. */
    public static function isRecentYear(int $year): bool
    {
        return $year >= now()->year - 2;
    }

    /**
     * Price in MMK, decided from what the verifier typed — never from the
     * search result, or the price itself would reveal whether a record exists
     * before anyone has paid.
     */
    public static function priceFor(string $kind, ?int $year = null): int
    {
        if ($kind === 'search' && $year !== null && self::isRecentYear($year)) {
            return (int) config('acvr.pricing.recent_mmk', 1000);
        }

        return (int) config('acvr.pricing.archive_mmk', 5000);
    }

    /** Bounded to the columns they are stored in: longer values (or a year outside MySQL's YEAR range) used to surface as a 500. */
    public static function searchRules(): array
    {
        return [
            'university_id' => 'required|exists:universities,id',
            'graduate_name' => 'required|string|max:255',
            'father_name' => 'required|string|max:255',
            'degree' => 'required|string|max:255',
            'graduation_year' => 'required|integer|min:1901|max:' . (date('Y') + 1),
            'notes' => 'nullable|string|max:1000',
        ];
    }

    public static function documentRules(): array
    {
        return [
            'university_id' => 'required|exists:universities,id',
            'document' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    private function paymentRequired()
    {
        return response()->json([
            'message' => 'Please pay for this verification by Visa / Mastercard.',
            'error' => 'PAYMENT_REQUIRED',
        ], 402);
    }

    public function verify(Request $request)
    {
        $validated = $request->validate(self::searchRules());

        if (self::requiresPayment($request->user())) {
            return $this->paymentRequired();
        }

        return response()->json(self::runSearch($validated, $request->user()));
    }

    /**
     * Run a typed search and record it. Used directly by staff, and by the
     * payment flow once a verifier's card payment has succeeded.
     */
    public static function runSearch(array $v, User $actor): array
    {
        $organisation = RegistrationRequest::where('email', $actor->email)->latest('id')->first();

        $student = Student::where('university_id', $v['university_id'])
            ->where('graduate_name', 'like', self::contains($v['graduate_name']))
            ->where('father_name', 'like', self::contains($v['father_name']))
            ->where('degree', 'like', self::contains($v['degree']))
            ->where('graduation_year', $v['graduation_year'])
            ->first();

        $slaDueAt = null;

        if ($student) {
            $result = 'verified';
            $status = 'success';
        } else {
            // Only recent graduation years get an instant "not found" —
            // older/archived records go to manual registrar review instead.
            $result = 'not_found';
            $recent = self::isRecentYear((int) $v['graduation_year']);
            $status = $recent ? 'failed' : 'pending';
            $slaDueAt = $recent ? null : now()->addDays(5);
        }

        $log = VerificationLog::create([
            'university_id' => $v['university_id'],
            'student_id' => $student?->id,
            'verifier_name' => $actor->name,
            'verifier_email' => $actor->email,
            'organization_type' => $organisation?->organization_type ?? '—',
            'organization_name' => $organisation?->organization_name ?? $actor->name,
            'searched_name' => $v['graduate_name'],
            'searched_father_name' => $v['father_name'],
            'searched_degree' => $v['degree'],
            'searched_year' => $v['graduation_year'],
            'result' => $result,
            'status' => $status,
            'sla_due_at' => $slaDueAt,
            'notes' => $v['notes'] ?? null,
        ]);

        if ($status === 'pending') {
            $log->update(['request_ref' => 'VR-' . str_pad((string) $log->id, 4, '0', STR_PAD_LEFT)]);
        }

        return self::present($log->fresh());
    }

    /** The result shape the verification result page reads. */
    public static function present(VerificationLog $log): array
    {
        $student = $log->student_id ? Student::with('university')->find($log->student_id) : null;

        return [
            'verified' => $log->result === 'verified',
            'result' => $log->result,
            'status' => $log->status,
            'pending' => $log->status === 'pending',
            'student' => $log->result === 'verified' ? $student : null,
            'log_id' => $log->id,
            'request_ref' => $log->request_ref,
            'sla_due_at' => $log->sla_due_at,
            'document_name' => $log->document_name,
        ];
    }

    /**
     * Raise a verification request by uploading the certificate itself.
     *
     * This is the path for older, Myanmar-language degrees that cannot be
     * typed into the search form — the registrar reads the scan and decides.
     * It always lands as `pending`.
     */
    public function submitWithDocument(Request $request)
    {
        $request->validate(self::documentRules());

        if (self::requiresPayment($request->user())) {
            return $this->paymentRequired();
        }

        try {
            [$stored, $original] = self::storeDocument($request->file('document'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }

        $log = self::createDocumentLog([
            'university_id' => (int) $request->university_id,
            'notes' => $request->notes,
            'document_file' => $stored,
            'document_name' => $original,
        ], $request->user());

        return response()->json(self::present($log), 201);
    }

    public static function documentDirectory(): string
    {
        return public_path('uploads/verification-documents');
    }

    /**
     * Save a certificate scan under an unguessable name with an extension
     * taken from its content (never the client's filename).
     *
     * @return array{0:string,1:string} [stored file name, original name]
     */
    public static function storeDocument(UploadedFile $file): array
    {
        $directory = self::documentDirectory();

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Upload folder could not be created on the server. Create "public/uploads/verification-documents" and make it writable (chmod 775).');
        }

        if (!is_writable($directory)) {
            throw new RuntimeException('Upload folder is not writable on the server. Run: chmod -R 775 public/uploads');
        }

        $name = UploadSafety::storedName($file, 'vreq', 'document');
        $original = mb_substr((string) $file->getClientOriginalName(), 0, 255);

        try {
            $file->move($directory, $name);
        } catch (\Throwable $e) {
            report($e);
            throw new RuntimeException('The document could not be saved on the server. Please check the upload folder permissions.');
        }

        return [$name, $original];
    }

    /** @param array{university_id:int,notes:?string,document_file:string,document_name:string} $p */
    public static function createDocumentLog(array $p, User $actor): VerificationLog
    {
        $organisation = RegistrationRequest::where('email', $actor->email)->latest('id')->first();

        // The queue's "Candidate Name" column is NOT NULL, and an upload-only
        // request has no typed name — the scan's filename is the best label.
        $label = trim((string) pathinfo($p['document_name'], PATHINFO_FILENAME));
        if ($label === '') {
            $label = 'Attached document';
        }

        $log = VerificationLog::create([
            'university_id' => $p['university_id'],
            'student_id' => null,
            'verifier_name' => $actor->name,
            'verifier_email' => $actor->email,
            'organization_type' => $organisation?->organization_type ?? '—',
            'organization_name' => $organisation?->organization_name ?? $actor->name,
            'searched_name' => mb_substr($label, 0, 255),
            'searched_father_name' => null,
            'searched_degree' => null,
            'searched_year' => null,
            'result' => 'not_found',
            'status' => 'pending',
            'sla_due_at' => now()->addDays(5),
            'notes' => $p['notes'] ?? null,
            'document_url' => '/uploads/verification-documents/' . $p['document_file'],
            'document_name' => $p['document_name'],
        ]);

        $log->update(['request_ref' => 'VR-' . str_pad((string) $log->id, 4, '0', STR_PAD_LEFT)]);

        return $log->fresh();
    }

    /**
     * Re-run a pending log's search against the current student database —
     * used by the "Review" action on the Verifier Dashboard's Pending
     * Requests tab, in case the university has since added the record.
     */
    public function recheck(Request $request, VerificationLog $verificationLog)
    {
        // Scope by caller: a verifier may only recheck their own requests, a
        // university admin only their own university's.
        $user = $request->user();
        if ($user && $user->isVerifier() && $verificationLog->verifier_email !== $user->email) {
            return response()->json(['message' => 'This request does not belong to your organisation.'], 403);
        }
        if ($user && $user->isUniversityAdmin() && $verificationLog->university_id !== $user->university_id) {
            return response()->json(['message' => 'This request belongs to another university.'], 403);
        }

        if ($verificationLog->status === 'pending') {
            $student = Student::where('university_id', $verificationLog->university_id)
                ->where('graduate_name', 'like', self::contains($verificationLog->searched_name))
                ->where('father_name', 'like', self::contains($verificationLog->searched_father_name))
                ->where('degree', 'like', self::contains($verificationLog->searched_degree))
                ->where('graduation_year', $verificationLog->searched_year)
                ->first();

            if ($student) {
                $verificationLog->update([
                    'student_id' => $student->id,
                    'result' => 'verified',
                    'status' => 'success',
                    'sla_due_at' => null,
                ]);
            }
        }

        return response()->json($verificationLog->fresh()->load(['university', 'student']));
    }

    /**
     * University Registrar reviews and resolves a pending verification request.
     */
    public function resolve(Request $request, VerificationLog $verificationLog)
    {
        $validated = $request->validate([
            'action' => 'required|in:approve,reject',
            'notes' => 'nullable|string|max:500',
            'archive_ref' => 'nullable|string|max:255',
            'student_id' => 'nullable|string|max:100',
            'nrc_number' => 'nullable|string|max:100',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|string|in:Male,Female,Other',
            // Only needed when the log carries no usable graduate details —
            // i.e. a request raised by uploading a certificate scan.
            'graduate_name' => 'nullable|string|max:255',
            'father_name' => 'nullable|string|max:255',
            'degree' => 'nullable|string|max:255',
            'graduation_year' => 'nullable|integer|min:1900|max:' . (date('Y') + 10),
        ]);

        // Only the owning university's registrar (or a super admin) may resolve
        // a request. Without this a verifier could approve their own pending
        // request and mint a "verified" credential for themselves.
        $user = $request->user();
        if (!$user || !($user->isSuperAdmin() || $user->isUniversityAdmin())) {
            return response()->json(['message' => 'Only university registrars may resolve verification requests.'], 403);
        }
        if ($user->isUniversityAdmin() && $verificationLog->university_id !== $user->university_id) {
            return response()->json(['message' => 'Unauthorized action for this university.'], 403);
        }

        // Only a PENDING request can be decided, and only once. Without this a
        // registrar could "reject" an instant check the verifier had already
        // received as VERIFIED, flipping the record. The row is locked so the
        // status check and the decision happen as one step.
        return DB::transaction(function () use ($verificationLog, $validated) {
            $locked = VerificationLog::whereKey($verificationLog->getKey())->lockForUpdate()->first();

            if (!$locked || $locked->status !== 'pending') {
                return response()->json([
                    'message' => 'This request has already been resolved. Refresh the queue to see its current status.',
                ], 422);
            }

            return $this->applyResolution($locked, $validated);
        });
    }

    /** The registrar's decision on a locked, still-pending request. */
    private function applyResolution(VerificationLog $verificationLog, array $validated)
    {
        if ($validated['action'] === 'approve') {
            // Match on every field the verifier searched on — matching by name
            // alone would attach the request to the wrong graduate whenever two
            // people share a name.
            $student = Student::where('university_id', $verificationLog->university_id)
                ->where('graduate_name', 'like', self::contains($verificationLog->searched_name))
                ->where('father_name', 'like', self::contains($verificationLog->searched_father_name))
                ->where('degree', 'like', self::contains($verificationLog->searched_degree))
                ->where('graduation_year', $verificationLog->searched_year)
                ->first();

            if (!$student) {
                // Digitising an archived record: the registrar must supply the
                // real identity details. Never invent an NRC, date of birth or
                // gender — this record becomes an authoritative credential.
                //
                // A request raised by uploading a certificate carries NO usable
                // graduate details: its searched_name is just the uploaded
                // file's name, which is not a person. Every field must then come
                // from the registrar, who is reading them off the document.
                // (Without this the insert fails outright, because the students
                // table requires father_name, degree and graduation_year.)
                $fromLog = $verificationLog->document_url
                    ? []
                    : [
                        'graduate_name' => $verificationLog->searched_name,
                        'father_name' => $verificationLog->searched_father_name,
                        'degree' => $verificationLog->searched_degree,
                        'graduation_year' => $verificationLog->searched_year,
                    ];

                $candidate = [];
                $missing = [];

                foreach ([
                    'graduate_name', 'father_name', 'degree', 'graduation_year',
                    'nrc_number', 'date_of_birth', 'gender',
                ] as $field) {
                    $value = $validated[$field] ?? null;

                    if (empty($value)) {
                        $value = $fromLog[$field] ?? null;
                    }
                    if (empty($value)) {
                        $missing[] = $field;
                    }

                    $candidate[$field] = $value;
                }

                if ($missing) {
                    return response()->json([
                        'message' => 'This request has no graduate details on file. Enter the graduate\'s real '
                            . implode(', ', $missing)
                            . ' — exactly as they appear in the archive ledger — before approving.',
                        'errors' => array_fill_keys($missing, ['This field is required to create an archived graduate record.']),
                    ], 422);
                }

                if (Student::where('nrc_number', $candidate['nrc_number'])->exists()) {
                    return response()->json([
                        'message' => 'A graduate record with this NRC number already exists. Please open that record instead of creating a duplicate.',
                        'errors' => ['nrc_number' => ['This NRC number is already registered.']],
                    ], 422);
                }

                $student = Student::create([
                    'university_id' => $verificationLog->university_id,
                    'graduate_name' => $candidate['graduate_name'],
                    'father_name' => $candidate['father_name'],
                    'gender' => $candidate['gender'],
                    'date_of_birth' => $candidate['date_of_birth'],
                    'nrc_number' => $candidate['nrc_number'],
                    // Optional on the form; read with a default — a request
                    // that left the key out entirely used to 500 here.
                    'student_id' => ($validated['student_id'] ?? null) ?: null,
                    'archive_ref' => $validated['archive_ref'] ?? null,
                    'degree' => $candidate['degree'],
                    'specialization' => null,
                    'graduation_year' => $candidate['graduation_year'],
                ]);
            } elseif (!empty($validated['archive_ref'])) {
                // The record already existed — still stamp it with the ledger
                // reference the registrar just confirmed it against, so the
                // provenance shows on the graduate record itself.
                $student->update(['archive_ref' => $validated['archive_ref']]);
            }

            $archiveNote = !empty($validated['archive_ref']) ? " [Archive Ref: {$validated['archive_ref']}]" : '';
            $finalNotes = ($validated['notes'] ?? 'Manually confirmed and approved by university registrar.') . $archiveNote;

            $verificationLog->update([
                'student_id' => $student->id,
                'status' => 'success',
                'result' => 'verified',
                'sla_due_at' => null,
                // `notes` stays as the verifier wrote it; the registrar's
                // wording lives in its own column so neither overwrites the
                // other.
                'resolution_notes' => $finalNotes,
            ]);
        } else {
            $finalNotes = $validated['notes'] ?? 'Record not found in university archives after manual review.';
            $verificationLog->update([
                'status' => 'failed',
                'result' => 'not_found',
                'sla_due_at' => null,
                'resolution_notes' => $finalNotes,
            ]);
        }

        return response()->json([
            'message' => $validated['action'] === 'approve'
                ? 'Verification request approved successfully. Record is now verified.'
                : 'Verification request rejected.',
            'log' => $verificationLog->fresh()->load(['university', 'student']),
        ]);
    }

    public function logs(Request $request)
    {
        $query = VerificationLog::with(['university', 'student']);

        // Filter by university if user is university admin
        if ($request->user() && $request->user()->isUniversityAdmin()) {
            $query->where('university_id', $request->user()->university_id);
        }

        // A verifier only ever sees requests submitted under their own email.
        // This must never be conditional: skipping it for an account with no
        // submissions yet would expose every organisation's searches (names,
        // NRC numbers, dates of birth) to a brand-new account.
        if ($request->user() && $request->user()->isVerifier()) {
            $query->where('verifier_email', $request->user()->email);
        }

        if ($request->has('university_id')) {
            $query->where('university_id', $request->university_id);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Registrar-declined requests. A `request_ref` is the discriminator:
        // only requests that were queued for manual review ever receive one,
        // so an instant "not found" search stays out of this list even though
        // it shares the `failed` status.
        if ($request->boolean('rejected')) {
            $query->where('status', 'failed')->whereNotNull('request_ref');
        }

        if ($request->has('result')) {
            $query->where('result', $request->result);
        }

        $logs = $query->orderBy('created_at', 'desc')->paginate(20);

        return response()->json($logs);
    }

    public function recentActivity(Request $request)
    {
        $query = VerificationLog::with(['university', 'student']);

        if ($request->user() && $request->user()->isUniversityAdmin()) {
            $query->where('university_id', $request->user()->university_id);
        }

        if ($request->user() && $request->user()->isVerifier()) {
            $query->where('verifier_email', $request->user()->email);
        }

        $activities = $query->orderBy('created_at', 'desc')->limit(10)->get();

        return response()->json($activities);
    }
}
