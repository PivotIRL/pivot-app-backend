<?php

namespace App\Organization\Http\Requests;

use App\Organization\Http\Requests\Concerns\HasOrganizationValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * The image of an organization event or workshop, sent as multipart/form-data.
 */
class UploadOrganizationActivityImageRequest extends FormRequest
{
    use HasOrganizationValidationMessages;

    // Authorization is handled by OrganizationPolicy in the controller.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The type is read from the file's contents, not its name. 5120 KB is 5 MB.
            'image' => ['bail', 'required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    public function image(): UploadedFile
    {
        return $this->file('image');
    }
}
