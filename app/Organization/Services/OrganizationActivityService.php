<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\ActivityFormat;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\ActivityTimeframe;
use App\Organization\Enums\AuditAction;
use App\Organization\Exceptions\OrganizationActionException;
use App\Organization\Models\Organization;
use App\Organization\Repositories\Contracts\OrganizationActivityRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Behaviour shared by organization events and workshops. Every change locks the row and writes its
 * audit entry in the same transaction.
 */
abstract class OrganizationActivityService
{
    public function __construct(
        protected OrganizationActivityRepositoryInterface $records,
        protected AuditLogger $audit,
        protected OrganizationActivityImageStorage $images,
    ) {}

    /** "event" or "workshop", used in error messages. */
    abstract protected function type(): string;

    /** @return array{created: AuditAction, updated: AuditAction, cancelled: AuditAction, deleted: AuditAction} */
    abstract protected function auditActions(): array;

    public function list(
        Organization $organization,
        ?ActivityStatus $status = null,
        ?ActivityTimeframe $when = null,
        ?string $search = null,
        int $perPage = 25,
        bool $withoutDrafts = false,
    ): LengthAwarePaginator {
        return $this->records->paginateFor($organization, $status, $when, $search, $perPage, $withoutDrafts);
    }

    /**
     * @template TRecord of Model
     *
     * @param  TRecord  $record
     * @return TRecord
     */
    public function show(Model $record): Model
    {
        return $record->load('creator:id,name');
    }

    /** @param  array<string, mixed>  $data  Validated values, dates in UTC. */
    public function create(Organization $organization, array $data, User $actor): Model
    {
        $data = $this->clearUnusedPlace($data, $data['format']);

        return DB::transaction(function () use ($organization, $data, $actor) {
            $record = $this->records->create($organization, [...$data, 'created_by' => $actor->id]);

            $this->recordChange('created', $organization, $record, $actor);

            return $this->show($record);
        });
    }

    /** @param  array<string, mixed>  $data  Any subset of the writable fields, validated, dates in UTC. */
    public function update(Organization $organization, Model $record, array $data, User $actor): Model
    {
        return DB::transaction(function () use ($organization, $record, $data, $actor) {
            $record = $this->records->lock($record);

            if ($record->hasEnded()) {
                throw OrganizationActionException::activityEnded($this->type());
            }

            $from = $record->status;
            $record->fill($data);

            if (! $from->canChangeTo($record->status)) {
                throw OrganizationActionException::invalidActivityStatusChange($this->type(), $from, $record->status);
            }

            $this->assertValidResult($record, $from);
            $record->fill($this->clearUnusedPlace([], $record->format));

            $changed = array_keys($record->getDirty());

            if ($changed !== []) {
                $this->records->save($record);

                $cancelled = $from !== $record->status && $record->status === ActivityStatus::CANCELLED;
                $this->recordChange($cancelled ? 'cancelled' : 'updated', $organization, $record, $actor, ['changed' => $changed]);
            }

            return $this->show($record);
        });
    }

    /**
     * Files cannot join a database transaction, so the order keeps the worst outcome to an unused
     * file: save the new file, change the row, and only then remove the old file. If anything before
     * the row is committed fails, the new file is removed and the record keeps its old image.
     */
    public function replaceImage(Organization $organization, Model $record, UploadedFile $image, User $actor): Model
    {
        // Cheap early check so an ended record never gets a file written. Repeated under the lock below.
        if ($record->hasEnded()) {
            throw OrganizationActionException::activityEnded($this->type());
        }

        $path = $this->images->store($organization, $this->type().'s', $image);

        try {
            [$saved, $previous] = DB::transaction(function () use ($organization, $record, $path, $actor) {
                $locked = $this->records->lock($record);

                if ($locked->hasEnded()) {
                    throw OrganizationActionException::activityEnded($this->type());
                }

                $previous = $locked->image_path;
                $locked->image_path = $path;
                $this->records->save($locked);

                $this->recordChange('updated', $organization, $locked, $actor, ['changed' => ['image_path']]);

                return [$locked, $previous];
            });
        } catch (Throwable $e) {
            $this->discardIfUnused($record, $path);

            throw $e;
        }

        // The row is committed, so the old file is no longer referenced. A failure here only logs.
        $this->images->delete($previous);

        return $this->show($saved);
    }

    public function delete(Organization $organization, Model $record, User $actor): void
    {
        $image = null;

        DB::transaction(function () use ($organization, $record, $actor, &$image) {
            $record = $this->records->lock($record);
            $image = $record->image_path;

            $this->records->delete($record);
            $this->recordChange('deleted', $organization, $record, $actor);
        });

        // Only after the row is gone. If the transaction failed, the record and its image both remain.
        $this->images->delete($image);
    }

    /**
     * Removes a newly stored file that no record points at. If the record cannot be checked, for example
     * because the connection dropped while committing, the file is kept: an unused file is harmless,
     * a record pointing at a missing file is not.
     */
    private function discardIfUnused(Model $record, string $path): void
    {
        try {
            $current = $this->records->imagePathOf($record);
        } catch (Throwable) {
            return;
        }

        if ($current !== $path) {
            $this->images->delete($path);
        }
    }

    /** Checks the record as it will be saved. */
    private function assertValidResult(Model $record, ActivityStatus $from): void
    {
        $startChanged = $record->isDirty('starts_at');

        $errors = OrganizationActivityRules::errors(
            format: $record->format,
            location: $record->location,
            meetingUrl: $record->meeting_url,
            startsAt: $record->starts_at,
            endsAt: $record->ends_at,
            // An unchanged start may already be in the past, for example while the session is running.
            mustStartInFuture: $startChanged,
        );

        $publishing = $from === ActivityStatus::DRAFT && $record->status === ActivityStatus::PUBLISHED;

        if ($publishing && ! $startChanged && $record->starts_at->lte(now())) {
            $errors['status'] = 'A draft whose start date has passed cannot be published.';
        }

        if ($record->capacity !== null && $record->capacity < $record->registeredCount()) {
            $errors['capacity'] = 'The capacity cannot be lower than the number of registered members.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Online sessions keep no location, and in person sessions keep no meeting link. */
    protected function clearUnusedPlace(array $data, string|ActivityFormat $format): array
    {
        $format = is_string($format) ? ActivityFormat::from($format) : $format;

        if (! $format->needsLocation()) {
            $data['location'] = null;
        }

        if (! $format->needsMeetingUrl()) {
            $data['meeting_url'] = null;
        }

        return $data;
    }

    protected function recordChange(
        string $change,
        Organization $organization,
        Model $record,
        User $actor,
        array $metadata = [],
    ): void {
        $this->audit->record(
            action: $this->auditActions()[$change],
            organization: $organization,
            target: $record,
            metadata: ['title' => $record->title, ...$metadata],
            actor: $actor,
        );
    }
}
