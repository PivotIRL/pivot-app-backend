<?php

namespace App\Organization\Http\Requests;

use App\Organization\Http\Requests\Concerns\IsPartialActivityUpdate;

/**
 * Any subset of the writable fields. See IsPartialActivityUpdate.
 */
class UpdateOrganizationEventRequest extends StoreOrganizationEventRequest
{
    use IsPartialActivityUpdate;
}
