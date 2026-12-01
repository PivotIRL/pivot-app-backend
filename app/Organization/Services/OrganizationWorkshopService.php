<?php

namespace App\Organization\Services;

use App\Organization\Enums\AuditAction;
use App\Organization\Repositories\Contracts\OrganizationWorkshopRepositoryInterface;

class OrganizationWorkshopService extends OrganizationActivityService
{
    public function __construct(
        OrganizationWorkshopRepositoryInterface $workshops,
        AuditLogger $audit,
        OrganizationActivityImageStorage $images,
    ) {
        parent::__construct($workshops, $audit, $images);
    }

    protected function type(): string
    {
        return 'workshop';
    }

    protected function auditActions(): array
    {
        return [
            'created' => AuditAction::ORGANIZATION_WORKSHOP_CREATED,
            'updated' => AuditAction::ORGANIZATION_WORKSHOP_UPDATED,
            'cancelled' => AuditAction::ORGANIZATION_WORKSHOP_CANCELLED,
            'deleted' => AuditAction::ORGANIZATION_WORKSHOP_DELETED,
        ];
    }
}
