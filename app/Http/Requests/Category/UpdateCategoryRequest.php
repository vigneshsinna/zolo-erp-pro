<?php

namespace App\Http\Requests\Category;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCategoryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $categoryId = $this->route('category');
        
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                // Rule::unique('categories')->ignore($categoryId)->where(function ($query) {
                //     return $query->where('is_active', 1);
                // }),
            ],
            'default_hsn_code' => ['nullable', 'string', 'regex:/^[0-9]{4}(?:[0-9]{2})?(?:[0-9]{2})?$/D'],
            'has_warranty' => 'nullable|in:0,1',
            'default_warranty_months' => 'nullable|integer|min:1|max:600',
            'image' => 'sometimes|nullable|image|mimes:jpg,jpeg,png,gif|max:1024',
            'icon'  => 'mimetypes:text/plain,image/png,image/jpeg,image/svg',
            'parent_id' => 'nullable|exists:categories,id',
            'is_active' => 'nullable|boolean',
            'is_sync_disable' => 'nullable|boolean',
            'woocommerce_category_id' => 'nullable|integer',
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
                Rule::unique('categories')->ignore($categoryId)->where(function ($query) {
                    return $query->where('is_active', 1);
                }),
            ],
            'featured' => 'nullable|boolean',
            'page_title' => 'nullable|string|max:255',
            'short_description' => 'nullable|string|max:1000',
        ];
    }
}
