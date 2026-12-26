<?php

namespace App\Http\Requests\Admin;

use App\Enums\ProduceCategory;

/** GET /api/admin/produces?search=&category=&per_page=&page= (BE-9.4.2). */
class ListAdminProducesRequest extends ListAdminContentRequest
{
    protected function categories(): array
    {
        return ProduceCategory::values();
    }
}
