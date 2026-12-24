<?php

namespace App\Services\Erp;

/**
 * An ERP that creates one item per variant. Its product payload also carries
 * `_variants`: the variant-scoped field mappings applied to each variant, with
 * the variant's options under `_options`.
 */
interface TakesProductVariants
{
}
