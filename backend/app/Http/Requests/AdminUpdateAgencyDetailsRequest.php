<?php

namespace App\Http\Requests;

use App\Models\AgencyProfile;
use App\Services\Support\StaffCapability;
use App\Support\NameNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Admin edit of an agency's name and company details. Contract, status and branding have their own endpoints. */
class AdminUpdateAgencyDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['name', 'legal_name', 'brand_name'] as $key) {
            if (is_string($this->input($key))) {
                $merge[$key] = NameNormalizer::organization($this->input($key));
            }
        }
        $this->merge($merge);
    }

    /** The manager already saved stays valid, so the other details can be edited after they lose the permission. */
    private function keepsManager(): bool
    {
        $agency = $this->route('agency');
        $current = AgencyProfile::query()->where('agency_id', $agency instanceof \App\Models\Agency ? $agency->id : $agency)->value('account_manager_id');

        return $current !== null && (int) $this->input('account_manager_id') === (int) $current;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $optional = ['sometimes', 'nullable'];

        return [
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'legal_name' => [...$optional, 'string', 'max:160'],
            'brand_name' => [...$optional, 'string', 'max:160'],
            'website' => [...$optional, 'url:http,https', 'max:255'],
            'industry' => [...$optional, 'string', 'max:100'],
            'country' => [...$optional, 'string', 'max:100'],
            'city' => [...$optional, 'string', 'max:100'],
            'address' => [...$optional, 'string', 'max:500'],
            'company_size' => [...$optional, Rule::in(AgencyProfile::COMPANY_SIZES)],
            'tax_number' => [...$optional, 'string', 'max:50'],
            'billing_email' => [...$optional, 'email', 'max:254'],
            'billing_contact_name' => [...$optional, 'string', 'max:120'],
            'account_manager_id' => [...$optional, 'integer', ...($this->keepsManager() ? [] : [Rule::exists('users', 'id')->where(fn ($query) => StaffCapability::accountManagerChoices($query))])],
            'internal_notes' => [...$optional, 'string', 'max:5000'],
        ];
    }
}
