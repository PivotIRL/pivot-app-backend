<?php

namespace App\Organization\Http\Requests;

use App\Organization\Http\Requests\Concerns\IsPartialActivityUpdate;

/**
 * Any subset of the writable fields. See IsPartialActivityUpdate. A capacity that is sent cannot be null.
 */
class UpdateOrganizationWorkshopRequest extends StoreOrganizationWorkshopRequest
{
    use IsPartialActivityUpdate;
}
