<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    /**
     * Page size from `?per_page=`, clamped to 1..$max.
     *
     * `min()` alone is not enough: a negative value slips under the cap and
     * Laravel then drops the LIMIT clause entirely — `per_page=-1` returned
     * every row of the table, or a 500 on MySQL ("offset without limit").
     */
    protected function perPage(Request $request, int $default, int $max): int
    {
        $value = (int) $request->input('per_page', $default);

        return $value < 1 ? $default : min($value, $max);
    }
}
