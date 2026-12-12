<?php

namespace App\Rules;

use App\Support\Locations;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Checks one level of an address against the locations data (BE-1.5.4):
 * a division must exist, a district must belong to the given division,
 * an upazila must belong to the given district. Values are the English names.
 *
 * Usage (field names default to division / district / upazila):
 *   'division' => ['required', 'string', new ValidLocation('division')],
 *   'district' => ['required', 'string', new ValidLocation('district')],
 *   'upazila'  => ['nullable', 'string', new ValidLocation('upazila')],
 */
class ValidLocation implements DataAwareRule, ValidationRule
{
    private array $data = [];

    /**
     * @param  'division'|'district'|'upazila'  $level
     */
    public function __construct(
        private string $level,
        private string $divisionField = 'division',
        private string $districtField = 'district',
    ) {
    }

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $division = $this->data[$this->divisionField] ?? null;
        $district = $this->data[$this->districtField] ?? null;

        $valid = match ($this->level) {
            'division' => Locations::hasDivision($value),
            'district' => Locations::hasDistrict($division, $value),
            'upazila' => Locations::hasUpazila($division, $district, $value),
        };

        if (! $valid) {
            $fail(match ($this->level) {
                'division' => 'Please choose a division from the list',
                'district' => 'Please choose a district in the selected division',
                'upazila' => 'Please choose an upazila in the selected district',
            });
        }
    }
}
