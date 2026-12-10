<?php

namespace App\Support;

use App\Models\CustomFieldDef;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The values of the custom fields of the entities (spec §4.4): the active
 * definitions, the validation rules by the type of the field and the merge
 * of the values of the form into the `custom_fields` JSONB of the entity.
 */
class CustomFields
{
    /**
     * The active definitions of one entity, in the order of the positions.
     *
     * @return Collection<int, CustomFieldDef>
     */
    public static function defs(Tenant $tenant, string $entity): Collection
    {
        return $tenant->customFieldDefs()
            ->where('entity', $entity)
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * The rules of the values: a required definition makes the field
     * mandatory, the type of the field is checked.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(Tenant $tenant, string $entity): array
    {
        $rules = [];

        foreach (self::defs($tenant, $entity) as $def) {
            $type = match ($def->type) {
                CustomFieldDef::TYPE_NUMBER => ['numeric'],
                CustomFieldDef::TYPE_DATE => ['date'],
                CustomFieldDef::TYPE_BOOL => ['boolean'],
                CustomFieldDef::TYPE_SELECT => [Rule::in($def->options ?? [])],
                default => ['string', 'max:1000'],
            };

            $rules['custom_fields.'.$def->key] = $def->required
                ? ['required', ...$type]
                : ['nullable', ...$type];
        }

        return $rules;
    }

    /**
     * The values of the form for one entity: only the keys of the active
     * definitions are written, an empty value clears the field.
     *
     * @return array<string, mixed>
     */
    public static function values(Tenant $tenant, string $entity, Request $request): array
    {
        $input = (array) $request->input('custom_fields', []);
        $values = [];

        foreach (self::defs($tenant, $entity) as $def) {
            if (! array_key_exists($def->key, $input)) {
                continue;
            }

            $value = $input[$def->key];

            $values[$def->key] = $value === '' || $value === null
                ? null
                : match ($def->type) {
                    CustomFieldDef::TYPE_BOOL => (bool) $value,
                    // «185000» stays an integer, «1.5» becomes a float.
                    CustomFieldDef::TYPE_NUMBER => is_numeric($value) ? $value + 0 : $value,
                    default => $value,
                };
        }

        return $values;
    }

    /**
     * The new values on top of the stored ones (the pattern of
     * `tenants.settings`): the keys absent from the form stay untouched.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function merge(Model $model, array $values): array
    {
        return array_merge($model->custom_fields ?? [], $values);
    }
}
