<?php

namespace App\Services\Erp;

/**
 * An ERP that can file a store product under a category named like its product
 * type, creating the category when it is missing. Used when Mappings has none.
 */
interface CreatesProductCategories
{
    public function productCategoryId(string $name): int|string;
}
