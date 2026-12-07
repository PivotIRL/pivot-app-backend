<?php

namespace App\Organization\Services;

use App\Organization\Exceptions\OrganizationActionException;
use App\Organization\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Files for organization events and workshops. They live on the public disk under
 * organizations/{organization id}/{events|workshops}/, with a generated name.
 *
 * The disk is configured not to throw, so every result is checked here. Storing fails loudly,
 * because nothing has changed yet. Deleting only logs, because by then the record no longer
 * points at the file and the worst outcome is an unused file.
 */
class OrganizationActivityImageStorage
{
    public const DISK = 'public';

    private const ROOT = 'organizations/';

    /**
     * The name comes from the file's contents, never from the uploaded name, so a hostile
     * name cannot choose where the file goes or what extension it has.
     *
     * @return string The stored path, relative to the disk.
     */
    public function store(Organization $organization, string $folder, UploadedFile $file): string
    {
        $directory = self::ROOT.$organization->getKey().'/'.$folder;

        try {
            $path = Storage::disk(self::DISK)->putFile($directory, $file);
        } catch (Throwable $e) {
            report($e);
            $path = false;
        }

        if (! is_string($path) || $path === '') {
            Log::error('Organization image could not be stored.', ['organization_id' => $organization->getKey(), 'directory' => $directory]);

            throw OrganizationActionException::imageNotStored();
        }

        return $path;
    }

    /** Never throws. Only paths this class could have created are ever removed. */
    public function delete(?string $path): void
    {
        if ($path === null || ! str_starts_with($path, self::ROOT) || str_contains($path, '..')) {
            return;
        }

        try {
            $deleted = Storage::disk(self::DISK)->delete($path);
        } catch (Throwable $e) {
            report($e);
            $deleted = false;
        }

        if (! $deleted) {
            Log::warning('Organization image could not be deleted and may need removing by hand.', ['path' => $path]);
        }
    }
}
