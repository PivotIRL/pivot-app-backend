<?php

namespace App\Organization\Repositories;

use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\ActivityTimeframe;
use App\Organization\Models\Organization;
use App\Organization\Repositories\Contracts\OrganizationActivityRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

abstract class OrganizationActivityRepository implements OrganizationActivityRepositoryInterface
{
    /** The organization's records of this type. */
    abstract protected function recordsOf(Organization $organization): HasMany;

    public function paginateFor(
        Organization $organization,
        ?ActivityStatus $status,
        ?ActivityTimeframe $when,
        ?string $search,
        int $perPage,
        bool $withoutDrafts = false,
    ): LengthAwarePaginator {
        // Upcoming records list the soonest first; everything else lists the latest first.
        $direction = $when === ActivityTimeframe::UPCOMING ? 'asc' : 'desc';

        return $this->recordsOf($organization)
            ->with('creator:id,name')
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($withoutDrafts, fn ($query) => $query->where('status', '!=', ActivityStatus::DRAFT))
            ->when($when === ActivityTimeframe::UPCOMING, fn ($query) => $query->upcoming())
            ->when($when === ActivityTimeframe::PAST, fn ($query) => $query->past())
            // % and _ in the search text are matched literally.
            ->when($search !== null, fn ($query) => $query->whereLike('title', '%'.addcslashes($search, '\\%_').'%'))
            ->orderBy('starts_at', $direction)
            ->orderBy('id', $direction)
            ->paginate($perPage);
    }

    public function create(Organization $organization, array $data): Model
    {
        return $this->recordsOf($organization)->create($data);
    }

    public function lock(Model $record): Model
    {
        return $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
    }

    public function save(Model $record): void
    {
        $record->save();
    }

    public function imagePathOf(Model $record): ?string
    {
        return $record->newQuery()->whereKey($record->getKey())->value('image_path');
    }

    public function delete(Model $record): void
    {
        $record->delete();
    }
}
