<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Errors\DomainError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Reads a request body by an explicit list of fields. Anything not listed never reaches a table. */
final class In
{
    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed> every listed field, null when absent
     */
    public static function take(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $fields = [];
            foreach ($validator->failed() as $field => $failed) {
                $fields[$field] = strtoupper((string) preg_replace('/(?<!^)[A-Z]/', '_$0', (string) array_key_first($failed)));
            }
            throw DomainError::validation($fields);
        }
        $data = $validator->validated();
        foreach (array_keys($rules) as $field) {
            if (! str_contains((string) $field, '.')) {
                $data[$field] ??= null;
            }
        }

        return $data;
    }
}
