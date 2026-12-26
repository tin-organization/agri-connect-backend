<?php

namespace App\Http\Requests\Admin;

use App\Enums\EquipmentCategory;

/** GET /api/admin/equipment?search=&category=&per_page=&page= (BE-9.4.2). */
class ListAdminEquipmentRequest extends ListAdminContentRequest
{
    protected function categories(): array
    {
        return EquipmentCategory::values();
    }
}
