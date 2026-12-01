<?php

namespace App\Organization\Services;

use App\Organization\Enums\AuditAction;
use App\Organization\Repositories\Contracts\OrganizationEventRepositoryInterface;

class OrganizationEventService extends OrganizationActivityService
{
    public function __construct(
        OrganizationEventRepositoryInterface $events,
        AuditLogger $audit,
        OrganizationActivityImageStorage $images,
    ) {
        parent::__construct($events, $audit, $images);
    }

    protected function type(): string
    {
        return 'event';
    }

    protected function auditActions(): array
    {
        return [
            'created' => AuditAction::ORGANIZATION_EVENT_CREATED,
            'updated' => AuditAction::ORGANIZATION_EVENT_UPDATED,
            'cancelled' => AuditAction::ORGANIZATION_EVENT_CANCELLED,
            'deleted' => AuditAction::ORGANIZATION_EVENT_DELETED,
        ];
    }
}
