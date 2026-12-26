<?php

namespace App\Http\Requests\Admin;

use App\Enums\BlogCategory;

/** GET /api/admin/blog?search=&category=&per_page=&page= (BE-9.4.2). */
class ListAdminBlogRequest extends ListAdminContentRequest
{
    protected function categories(): array
    {
        return BlogCategory::values();
    }
}
