<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Checks the file signature (magic bytes) instead of trusting the extension or the reported MIME type.
 * A valid PDF must start with "%PDF-" (ISO 32000). Defense in depth on top of `mimes`/`mimetypes`.
 */
class PdfMagicBytes implements ValidationRule
{
    private const SIGNATURE = '%PDF-';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail('The :attribute must be a valid uploaded file.');
            return;
        }

        $handle = @fopen($value->getRealPath(), 'rb');
        $header = $handle ? fread($handle, strlen(self::SIGNATURE)) : false;
        if ($handle) {
            fclose($handle);
        }

        if ($header !== self::SIGNATURE) {
            $fail('The :attribute is not a valid PDF document (invalid file signature).');
        }
    }
}
