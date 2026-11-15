<?php

/**
 * ============================================================================
 *
 * @author      redfluz
 *
 * @github      https://github.com/redfluz
 *
 * @youtube     https://www.youtube.com/@redfluz
 *
 * @contact     corex2020@icloud.com
 *
 * @customer
 *
 * @copyright   Copyright (c) 2026 redfluz. All Rights Reserved.
 * ============================================================================
 *
 * PROPRIETARY AND CONFIDENTIAL
 *
 * All code, concepts, and intellectual property contained in this file are the
 * exclusive property of redfluz. Unauthorized copying, distribution, modification,
 * reverse engineering, or public display of this software via any medium is
 * strictly prohibited without explicit written permission from the copyright owner.
 */

declare(strict_types=1);

namespace App\Http\Requests\Inventory\Product;

use App\Enums\FileAction;
use App\Enums\FileResources;
use App\Enums\Inventory\AcquisitionType;
use App\Enums\UploadType;
use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

use function in_array;

/**
 * The fields a product is created from.
 *
 * The rules live here rather than in the controller so that the controller can be
 * handed a request that has already been checked. A rule stated once cannot be
 * stated twice in two places that then disagree.
 *
 * Images and variants are included here because the form sends them, but they are
 * processed separately by the controller: each image becomes its own attachment
 * row and each variant becomes its own product row.
 */
class StoreProductRequest extends ProductRequest
{
    /**
     * Who may create a product.
     *
     * The permission lives here rather than in the controller, so that the request
     * says everything about who may send it and what it must contain. Laravel
     * asks this before the controller runs, so a request that is not permitted
     * never reaches the action it was meant to guard.
     *
     * It refuses by redirecting with an explanation and writing the attempt to
     * the log, which is what this check has always done and what returning a
     * plain false would lose.
     */
    public function authorize(): bool
    {
        return $this->allows(FileResources::PRODUCTS, FileAction::ADD);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:100', Rule::unique('products', 'sku')],
            'barcode' => ['nullable', 'string', 'max:100'],
            'mpn' => ['nullable', 'string', 'max:100'],
            'brand_id' => ['nullable', 'uuid', 'exists:brands,id'],
            'supplier_company_id' => [
                'nullable',
                'uuid',
                Rule::exists('companies', 'id')->where(fn (Builder $query) => $query->where('is_creditor', true)),
            ],
            'product_category_id' => ['required', 'uuid', 'exists:product_categories,id'],
            'product_type_id' => [
                'required',
                'uuid',
                Rule::exists('product_types', 'id')
                    ->where('product_category_id', $this->inputStringOrEmpty('product_category_id')),
            ],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => [
                'file',
                UploadType::DOCUMENT_AND_IMAGES->rule(),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    $extension = strtolower((string) $value->getClientOriginalExtension());
                    $isImage = in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true);
                    $maxKb = $isImage ? 8000 : 20480;

                    if (($value->getSize() / 1024) > $maxKb) {
                        $fail($isImage
                            ? __('products.validation.attachment_too_large_image', ['name' => $value->getClientOriginalName()])
                            : __('products.validation.attachment_too_large_doc', ['name' => $value->getClientOriginalName()]));
                    }
                },
            ],
            'base_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'warranty_months' => ['required', 'integer', 'min:-1', 'max:120'],
            'default_tax_id' => ['nullable', 'uuid', 'exists:taxes,id'],
            'default_discount_id' => ['nullable', 'uuid', 'exists:discounts,id'],
            'description' => ['nullable', 'string'],
            'is_service' => ['nullable', 'boolean'],
            'default_acquisition_type' => ['required', Rule::enum(AcquisitionType::class)],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'reorder_quantity' => ['nullable', 'numeric', 'min:0'],
            'variants' => ['nullable', 'array', 'max:'.Controller::detailGridRows()],
            'variants.*.variant_name' => ['nullable', 'string', 'max:255', 'required_with:variants.*.sku'],
            'variants.*.sku' => [
                'nullable',
                'string',
                'max:100',
                'distinct:ignore_case',
                'required_with:variants.*.variant_name',
                Rule::unique('products', 'sku'),
            ],
            'variants.*.variant_details' => ['nullable', 'string'],
            'variants.*.base_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.inherits_selling_price' => ['nullable', 'boolean'],
            'variants.*.selling_price' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
