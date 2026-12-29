<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates an attachment upload before it reaches AttachmentController: a single
 * required file. The authoritative space-aware, per-type size/type check lives
 * in AttachmentService; a default-only form limit would reject valid overrides.
 */
#[Internal]
final class UploadAttachmentRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
        ];
    }
}
