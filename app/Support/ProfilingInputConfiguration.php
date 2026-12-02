<?php

namespace App\Support;

use App\Models\ProfileValue;
use App\Models\ProfilingFieldDefinition;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProfilingInputConfiguration
{
    private const OTHER = 'other';

    private const NONE = 'none';

    /** @return array<string, mixed> */
    public function input(ProfilingFieldDefinition $definition): array
    {
        $key = $definition->field_key;
        $configured = config("profiling.field_inputs.$key", []);
        $input = is_array($configured) ? $configured : [];

        return array_merge([
            'input_type' => $definition->data_type,
            'status' => 'pending',
            'searchable' => false,
            'allow_other' => false,
            'allow_none' => false,
            'supports_not_applicable' => false,
        ], $input);
    }

    /** @return array<string, mixed> */
    public function publicInput(ProfilingFieldDefinition $definition): array
    {
        $input = $this->input($definition);
        $inputType = (string) $input['input_type'];
        $options = [];

        foreach ($this->optionSets($input) as $setKey => $labels) {
            $options[$setKey] = array_map(
                fn (string $label): array => [
                    'value' => $this->optionValue($label),
                    'label' => $label,
                    'is_other' => $this->optionValue($label) === self::OTHER,
                    'is_none' => $this->optionValue($label) === self::NONE,
                ],
                $labels,
            );
        }

        return [
            'input_type' => $inputType,
            'status' => (string) $input['status'],
            'searchable' => (bool) $input['searchable'],
            'allow_other' => (bool) $input['allow_other'],
            'allow_none' => (bool) $input['allow_none'],
            'supports_not_applicable' => (bool) $input['supports_not_applicable'],
            'options' => $options,
            'groups' => array_map(
                static fn (mixed $group): array => is_array($group) ? [
                    'label' => (string) ($group['label'] ?? ''),
                    'set' => (string) ($group['set'] ?? ''),
                ] : [],
                is_array($input['groups'] ?? null) ? $input['groups'] : [],
            ),
            'indicators' => array_map(
                static fn (mixed $indicator): array => is_array($indicator) ? [
                    'label' => (string) ($indicator['label'] ?? ''),
                    'set' => (string) ($indicator['set'] ?? 'individual_status'),
                ] : [],
                is_array($input['indicators'] ?? null) ? $input['indicators'] : [],
            ),
            'note' => $inputType === 'short_text' || $inputType === 'long_text'
                ? null
                : config('profiling.working_classification_note'),
        ];
    }

    public function effectiveDataType(ProfilingFieldDefinition $definition): string
    {
        return (string) $this->input($definition)['input_type'];
    }

    /** @return array<string, string> */
    public function optionLabels(ProfilingFieldDefinition $definition): array
    {
        $labels = [];

        foreach ($this->optionSets($this->input($definition)) as $options) {
            foreach ($options as $label) {
                $labels[$this->optionValue($label)] = $label;
            }
        }

        return $labels;
    }

    /** @return array{state: string, columns: array<string, mixed>} */
    public function normalize(
        ProfilingFieldDefinition $definition,
        string $state,
        mixed $value,
    ): array {
        $blankColumns = $this->blankColumns();

        if ($state !== 'recorded') {
            if ($value !== null) {
                throw ValidationException::withMessages([
                    'value' => 'A value must not be supplied when the field is not recorded.',
                ]);
            }

            if ((bool) $definition->is_required) {
                throw ValidationException::withMessages([
                    'state' => 'This profiling field is required and must be recorded.',
                ]);
            }

            return ['state' => $state, 'columns' => $blankColumns];
        }

        $inputType = $this->effectiveDataType($definition);

        if ($inputType === 'short_text' || $inputType === 'long_text') {
            if (! is_string($value) || trim($value) === '') {
                throw ValidationException::withMessages(['value' => 'A text value is required.']);
            }

            $limit = $inputType === 'short_text' ? 255 : 10000;
            $text = trim($value);

            if (mb_strlen($text) > $limit) {
                throw ValidationException::withMessages(['value' => "The value must not exceed {$limit} characters."]);
            }

            $columns = $blankColumns;
            $columns['value_text'] = $text;

            return ['state' => 'recorded', 'columns' => $columns];
        }

        if ($inputType === 'integer' || $inputType === 'decimal') {
            if ($inputType === 'integer') {
                if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
                    throw ValidationException::withMessages(['value' => 'An integer value is required.']);
                }
                $columns = $blankColumns;
                $columns['value_number'] = (int) $value;
            } else {
                if (! is_numeric($value)) {
                    throw ValidationException::withMessages(['value' => 'A numeric value is required.']);
                }
                $columns = $blankColumns;
                $columns['value_number'] = (float) $value;
            }

            return ['state' => 'recorded', 'columns' => $columns];
        }

        if ($inputType === 'date') {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                throw ValidationException::withMessages(['value' => 'A date in YYYY-MM-DD format is required.']);
            }

            $parts = explode('-', $value);

            if (! checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
                throw ValidationException::withMessages(['value' => 'The date is invalid.']);
            }

            $columns = $blankColumns;
            $columns['value_date'] = $value;

            return ['state' => 'recorded', 'columns' => $columns];
        }

        if ($inputType === 'boolean') {
            if (is_bool($value)) {
                $boolean = $value;
            } elseif (is_int($value) && in_array($value, [0, 1], true)) {
                $boolean = $value === 1;
            } elseif (is_string($value) && in_array(strtolower($value), ['yes', 'true', '1', 'no', 'false', '0'], true)) {
                $boolean = in_array(strtolower($value), ['yes', 'true', '1'], true);
            } else {
                throw ValidationException::withMessages(['value' => 'A yes or no value is required.']);
            }

            $columns = $blankColumns;
            $columns['value_boolean'] = $boolean;

            return ['state' => 'recorded', 'columns' => $columns];
        }

        if ($inputType === 'single_select' && $definition->data_type === 'short_text' && is_string($value)) {
            return $this->legacyTextColumns($value);
        }

        if ($inputType === 'single_select' && $definition->data_type === 'boolean' && is_bool($value)) {
            return $this->legacyBooleanColumns($value);
        }

        if ($inputType === 'single_select') {
            $parsed = $this->parseSingle($value);
            $allowed = $this->optionValues($definition, (string) ($this->input($definition)['set'] ?? ''));
            $option = $this->mapLegacyOption($definition, $parsed['option'], $allowed);

            if (! in_array($option, $allowed, true)) {
                throw ValidationException::withMessages(['value' => 'The selected option is not allowed.']);
            }

            $specification = $this->sanitizeSpecification($parsed['specification'], $option === self::OTHER);
            $columns = $blankColumns;
            $columns['value_option'] = $option;
            $columns['value_text'] = $specification;
            $columns['value_options'] = [
                'values' => [$option],
                'other_text' => $specification,
            ];

            return ['state' => 'recorded', 'columns' => $columns];
        }

        if ($inputType === 'multi_select' && $definition->data_type === 'short_text' && is_string($value)) {
            return $this->legacyTextColumns($value);
        }

        if ($inputType === 'multi_select') {
            $parsed = $this->parseMulti($value);
            $allowed = $this->optionValues($definition, (string) ($this->input($definition)['set'] ?? ''));
            $selected = [];

            foreach ($parsed['options'] as $option) {
                $mapped = $this->mapLegacyOption($definition, $option, $allowed);

                if (! in_array($mapped, $allowed, true)) {
                    throw ValidationException::withMessages(['value' => 'One or more selected options are not allowed.']);
                }

                $selected[] = $mapped;
            }

            $selected = array_values(array_unique($selected));

            if ($selected === []) {
                throw ValidationException::withMessages(['value' => 'At least one allowed option is required.']);
            }

            $this->assertNoneConflicts($definition, $selected, $allowed);
            $specification = $this->sanitizeSpecification($parsed['specification'], in_array(self::OTHER, $selected, true));
            $columns = $blankColumns;
            $columns['value_text'] = $specification;
            $columns['value_options'] = [
                'values' => $selected,
                'other_text' => $specification,
            ];

            return ['state' => 'recorded', 'columns' => $columns];
        }

        if ($inputType === 'classified_select' && $definition->data_type === 'short_text' && is_string($value)) {
            return $this->legacyTextColumns($value);
        }

        if ($inputType === 'classified_select') {
            $parsed = $this->parseClassified($value);
            $groups = is_array($this->input($definition)['groups'] ?? null) ? $this->input($definition)['groups'] : [];
            $stored = [];

            foreach ($groups as $groupKey => $group) {
                $set = is_array($group) ? (string) ($group['set'] ?? '') : '';
                $allowed = $this->optionValues($definition, $set);
                $raw = $parsed['groups'][$groupKey] ?? null;

                if (! is_string($raw) || $raw === '') {
                    throw ValidationException::withMessages(['value' => "Select an option for {$groupKey}."]);
                }

                $option = $this->mapLegacyOption($definition, $raw, $allowed);

                if (! in_array($option, $allowed, true)) {
                    throw ValidationException::withMessages(['value' => 'The selected option is not allowed.']);
                }

                $stored[$groupKey] = $option;
            }

            $specification = $this->sanitizeSpecification($parsed['specification'], in_array(self::OTHER, $stored, true));
            $columns = $blankColumns;
            $columns['value_text'] = $specification;
            $columns['value_options'] = [
                'values' => $stored,
                'other_text' => $specification,
            ];

            return ['state' => 'recorded', 'columns' => $columns];
        }

        if ($inputType === 'indicator_group') {
            if (! $this->workingConfigEnabled($definition)) {
                throw ValidationException::withMessages(['value' => 'Official configuration is pending for this field.']);
            }

            $indicators = is_array($value) && isset($value['indicators']) && is_array($value['indicators'])
                ? $value['indicators']
                : (is_array($value) ? $value : []);
            $configured = is_array($this->input($definition)['indicators'] ?? null) ? $this->input($definition)['indicators'] : [];
            $stored = [];

            foreach ($configured as $key => $indicator) {
                $set = is_array($indicator) ? (string) ($indicator['set'] ?? 'individual_status') : 'individual_status';
                $allowed = $this->optionValues($definition, $set);
                $raw = $indicators[$key] ?? null;

                if (! is_string($raw) || $raw === '') {
                    throw ValidationException::withMessages(['value' => "Select a status for {$key}."]);
                }

                $status = $this->mapLegacyOption($definition, $raw, $allowed);

                if (! in_array($status, $allowed, true)) {
                    throw ValidationException::withMessages(['value' => 'One or more indicator statuses are not allowed.']);
                }

                $stored[$key] = $status;
            }

            foreach (is_array($this->input($definition)['conflicts'] ?? null) ? $this->input($definition)['conflicts'] : [] as $conflict) {
                if (! is_array($conflict) || count($conflict) < 2) {
                    continue;
                }

                $first = (string) $conflict[0];
                $second = (string) $conflict[1];

                if (($stored[$first] ?? null) === 'yes' && ($stored[$second] ?? null) === 'yes') {
                    throw ValidationException::withMessages([
                        'value' => 'A resident cannot be classified as both ISY and OSY for the same reporting period.',
                    ]);
                }
            }

            $columns = $blankColumns;
            $columns['value_options'] = ['values' => $stored];

            return ['state' => 'recorded', 'columns' => $columns];
        }

        throw ValidationException::withMessages(['field_key' => 'The field data type is unsupported.']);
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    public function withLegacyPreservation(
        ProfilingFieldDefinition $definition,
        array $columns,
        ?ProfileValue $existing,
    ): array {
        if ($existing === null) {
            return $columns;
        }

        $inputType = $this->effectiveDataType($definition);

        if (! in_array($inputType, ['single_select', 'multi_select', 'classified_select', 'indicator_group'], true)) {
            return $columns;
        }

        $legacy = $this->legacyValues($this->valueOptions($existing));
        $previous = trim((string) ($existing->value_text ?? ''));

        if ($previous !== '' && $previous !== trim((string) ($columns['value_text'] ?? '')) && ! in_array($previous, $legacy, true)) {
            $legacy[] = $previous;
        }

        $storedOptions = is_array($columns['value_options'] ?? null) ? $columns['value_options'] : [];
        $columns['value_options'] = array_merge($storedOptions, ['legacy_values' => $legacy]);

        return $columns;
    }

    public function typedValue(ProfilingFieldDefinition $definition, ProfileValue $value): mixed
    {
        $inputType = $this->effectiveDataType($definition);
        $options = $this->valueOptions($value);
        $legacy = $this->legacyValues($options);

        if ($inputType === 'single_select') {
            if (is_string($value->value_option) && $value->value_option !== '') {
                $public = $this->publicValue($definition, $value->value_option, $value->value_text);

                return $legacy === [] ? $public : array_merge($public, ['legacy' => $legacy]);
            }

            $legacyText = trim((string) ($value->value_text ?? ''));

            if (is_bool($value->value_boolean)) {
                return $value->value_boolean;
            }

            if ($legacyText !== '') {
                return $legacyText;
            }
        }

        if ($inputType === 'multi_select' || $inputType === 'classified_select' || $inputType === 'indicator_group') {
            $values = $options['values'] ?? null;
            $otherText = is_string($options['other_text'] ?? null) ? $options['other_text'] : null;

            if (is_array($values)) {
                $public = $this->publicValue($definition, $values, $otherText);

                return $legacy === [] ? $public : array_merge($public, ['legacy' => $legacy]);
            }
        }

        $legacyText = trim((string) ($value->value_text ?? ''));

        if ($legacyText !== '') {
            return $legacyText;
        }

        if ($legacy !== []) {
            return ['legacy' => $legacy];
        }

        return match ($inputType) {
            'short_text', 'long_text' => $value->value_text,
            'integer', 'decimal' => $value->value_number,
            'date' => is_string($value->value_date) ? substr($value->value_date, 0, 10) : null,
            'boolean' => $value->value_boolean,
            default => $value->value_option ?? $value->value_text,
        };
    }

    /** @return array<string, mixed> */
    private function valueOptions(ProfileValue $value): array
    {
        $raw = $value->getAttribute('value_options');

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, string>
     */
    private function legacyValues(array $options): array
    {
        $raw = $options['legacy_values'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        $values = [];

        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $values[] = $item;
            }
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function blankColumns(): array
    {
        return [
            'value_text' => null,
            'value_number' => null,
            'value_date' => null,
            'value_boolean' => null,
            'value_option' => null,
            'value_options' => null,
        ];
    }

    /** @return array{state: string, columns: array<string, mixed>} */
    private function legacyTextColumns(string $value): array
    {
        $text = trim($value);

        if ($text === '') {
            throw ValidationException::withMessages(['value' => 'A text value is required.']);
        }

        if (mb_strlen($text) > 255) {
            throw ValidationException::withMessages(['value' => 'The value must not exceed 255 characters.']);
        }

        $columns = $this->blankColumns();
        $columns['value_text'] = $text;
        $columns['value_options'] = ['legacy_values' => [$text]];

        return ['state' => 'recorded', 'columns' => $columns];
    }

    /** @return array{state: string, columns: array<string, mixed>} */
    private function legacyBooleanColumns(bool $value): array
    {
        $columns = $this->blankColumns();
        $columns['value_boolean'] = $value;

        return ['state' => 'recorded', 'columns' => $columns];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array<int, string>>
     */
    private function optionSets(array $input): array
    {
        $sets = [];

        foreach (['set' => (string) ($input['set'] ?? ''), ...is_array($input['groups'] ?? null) ? $input['groups'] : [], ...is_array($input['indicators'] ?? null) ? $input['indicators'] : []] as $set) {
            $key = is_array($set) ? (string) ($set['set'] ?? '') : (string) $set;

            if ($key === '') {
                continue;
            }

            $configured = config("profiling.classification_sets.$key", []);
            $labels = is_array($configured) ? $configured : [];

            if (($input['allow_other'] ?? false) === true && ! in_array('Other', $labels, true)) {
                $labels[] = 'Other';
            }

            if (($input['allow_none'] ?? false) === true && ! in_array('None', $labels, true)) {
                $labels[] = 'None';
            }

            $sets[$key] = array_values(array_map(
                static fn (mixed $label): string => is_scalar($label) ? (string) $label : '',
                $labels,
            ));
        }

        return $sets;
    }

    /** @return array<int, string> */
    private function optionValues(ProfilingFieldDefinition $definition, string $set): array
    {
        $input = $this->input($definition);
        $configured = config("profiling.classification_sets.$set", []);
        $labels = is_array($configured) ? $configured : [];

        if (($input['allow_other'] ?? false) === true && ! in_array('Other', $labels, true)) {
            $labels[] = 'Other';
        }

        if (($input['allow_none'] ?? false) === true && ! in_array('None', $labels, true)) {
            $labels[] = 'None';
        }

        return array_values(array_unique(array_map(
            fn (mixed $label): string => $this->optionValue(is_scalar($label) ? (string) $label : ''),
            $labels,
        )));
    }

    private function optionValue(string $label): string
    {
        $value = Str::slug($label, '_');

        return $value === '' ? strtolower(trim($label)) : $value;
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function mapLegacyOption(ProfilingFieldDefinition $definition, string $value, array $allowed): string
    {
        $needle = Str::slug($value, '_');

        foreach ($allowed as $option) {
            if ($needle === $option) {
                return $option;
            }
        }

        foreach ($this->optionSets($this->input($definition)) as $labels) {
            foreach ($labels as $label) {
                if (strcasecmp(trim($value), $label) === 0 && in_array($this->optionValue($label), $allowed, true)) {
                    return $this->optionValue($label);
                }
            }
        }

        return $needle;
    }

    /**
     * @param  array<int, string>  $selected
     * @param  array<int, string>  $allowed
     */
    private function assertNoneConflicts(ProfilingFieldDefinition $definition, array $selected, array $allowed): void
    {
        if (! in_array(self::NONE, $allowed, true) || ! in_array(self::NONE, $selected, true)) {
            return;
        }

        if (count($selected) > 1) {
            throw ValidationException::withMessages([
                'value' => 'None cannot be selected together with other options.',
            ]);
        }
    }

    /** @return array{option: string, specification: string|null} */
    private function parseSingle(mixed $value): array
    {
        if (is_string($value)) {
            return ['option' => $value, 'specification' => null];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages(['value' => 'Select one allowed option.']);
        }

        $option = $value['option'] ?? $value['value'] ?? null;
        $specification = $value['specification'] ?? $value['other_text'] ?? null;

        if (! is_string($option) || trim($option) === '') {
            throw ValidationException::withMessages(['value' => 'Select one allowed option.']);
        }

        return [
            'option' => $option,
            'specification' => is_string($specification) ? $specification : null,
        ];
    }

    /** @return array{options: array<int, string>, specification: string|null} */
    private function parseMulti(mixed $value): array
    {
        if (is_array($value) && array_key_exists('options', $value)) {
            $raw = $value['options'];
            $specification = $value['specification'] ?? $value['other_text'] ?? null;
        } elseif (is_array($value) && array_key_exists('values', $value)) {
            $raw = $value['values'];
            $specification = $value['other_text'] ?? $value['specification'] ?? null;
        } else {
            $raw = $value;
            $specification = null;
        }

        if (! is_array($raw)) {
            throw ValidationException::withMessages(['value' => 'Select at least one allowed option.']);
        }

        $options = [];

        foreach ($raw as $item) {
            if (! is_string($item)) {
                throw ValidationException::withMessages(['value' => 'One or more selected options are invalid.']);
            }

            $options[] = $item;
        }

        return [
            'options' => $options,
            'specification' => is_string($specification) ? $specification : null,
        ];
    }

    /** @return array{groups: array<string, string>, specification: string|null} */
    private function parseClassified(mixed $value): array
    {
        if (! is_array($value)) {
            throw ValidationException::withMessages(['value' => 'Select the required classifications.']);
        }

        $raw = $value['groups'] ?? $value;
        $specification = $value['specification'] ?? $value['other_text'] ?? null;

        if (! is_array($raw)) {
            throw ValidationException::withMessages(['value' => 'Select the required classifications.']);
        }

        $groups = [];

        foreach ($raw as $key => $item) {
            if (is_string($item)) {
                $groups[(string) $key] = $item;
            }
        }

        return [
            'groups' => $groups,
            'specification' => is_string($specification) ? $specification : null,
        ];
    }

    private function sanitizeSpecification(?string $value, bool $required): ?string
    {
        $sanitized = trim(preg_replace('/\s+/u', ' ', strip_tags($value ?? '')) ?? '');

        if ($sanitized === '') {
            if ($required) {
                throw ValidationException::withMessages([
                    'value' => 'Specify the Other answer before saving.',
                ]);
            }

            return null;
        }

        if (mb_strlen($sanitized) > 255) {
            throw ValidationException::withMessages([
                'value' => 'The Other specification must not exceed 255 characters.',
            ]);
        }

        return $sanitized;
    }

    private function workingConfigEnabled(ProfilingFieldDefinition $definition): bool
    {
        return (bool) config('profiling.field_inputs.'.$definition->field_key.'.enabled', false);
    }

    private function publicValue(ProfilingFieldDefinition $definition, mixed $value, ?string $otherText): mixed
    {
        if (is_string($value)) {
            return [
                'option' => $value,
                'specification' => $otherText,
            ];
        }

        if (is_array($value)) {
            $keys = [];

            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    $keys[$key] = is_string($item) ? $item : '';
                } elseif (is_string($item)) {
                    $keys[] = $item;
                }
            }

            if (array_is_list($keys)) {
                return [
                    'options' => $keys,
                    'specification' => $otherText,
                ];
            }

            if (isset($keys['isy'], $keys['osy']) || isset($keys['day_care'], $keys['snp'])) {
                return ['indicators' => $keys];
            }

            return [
                'groups' => $keys,
                'specification' => $otherText,
            ];
        }

        return $value;
    }
}
