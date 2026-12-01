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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Behaviour shared by organization events and workshops. Every change locks the row and writes its
 * audit entry in the same transaction.
 */
abstract class OrganizationActivityService
{
    public function __construct(
        protected OrganizationActivityRepositoryInterface $records,
        protected AuditLogger $audit,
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
    ): LengthAwarePaginator {
        return $this->records->paginateFor($organization, $status, $when, $search, $perPage);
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

    public function delete(Organization $organization, Model $record, User $actor): void
    {
        DB::transaction(function () use ($organization, $record, $actor) {
            $record = $this->records->lock($record);

            $this->records->delete($record);
            $this->recordChange('deleted', $organization, $record, $actor);
        });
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
    private function clearUnusedPlace(array $data, string|ActivityFormat $format): array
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

    private function recordChange(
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
