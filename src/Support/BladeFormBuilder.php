<?php

declare(strict_types=1);

namespace Grazulex\LaravelTurbomaker\Support;

use Grazulex\LaravelTurbomaker\Schema\Field;
use Grazulex\LaravelTurbomaker\Schema\Schema;
use Illuminate\Support\Str;

/**
 * Builds the Blade markup of a form from the fields of a schema
 *
 * The markup reads the record being edited from an optional $model variable,
 * so the same fields serve the create and the edit views.
 *
 * Field names end up in Blade expressions and HTML attributes: only fields
 * whose name is a plain identifier get a control, the others are left out.
 * The values of enum and set fields never reach the template as Blade or HTML code.
 */
final class BladeFormBuilder
{
    /**
     * Column types a user cannot type in a form
     */
    private const UNSUPPORTED_TYPES = [
        'binary', 'blob', 'geometry', 'geometrycollection', 'linestring', 'multilinestring',
        'multipoint', 'multipolygon', 'point', 'polygon', 'morphs', 'nullablemorphs',
        'uuidmorphs', 'nullableuuidmorphs', 'ulidmorphs', 'nullableulidmorphs', 'remembertoken',
    ];

    private const TEXTAREA_TYPES = ['text', 'longtext', 'mediumtext', 'tinytext', 'json', 'jsonb'];

    private const INTEGER_TYPES = [
        'integer', 'int', 'biginteger', 'mediuminteger', 'smallinteger', 'tinyinteger',
        'unsignedinteger', 'unsignedbiginteger', 'unsignedmediuminteger', 'unsignedsmallinteger',
        'unsignedtinyinteger', 'foreignid', 'year',
    ];

    private const DECIMAL_TYPES = ['decimal', 'unsigneddecimal', 'float', 'double', 'money'];

    private const DATETIME_TYPES = ['datetime', 'datetimetz', 'timestamp', 'timestamptz'];

    /**
     * Blade markup of every form control, one block per field
     *
     * @param  Schema|null  $schema  Without schema, the form holds the default "name" field
     * @param  array<int, string>  $belongsTo  Related models given with --belongs-to
     */
    public function build(?Schema $schema, array $belongsTo = []): string
    {
        $blocks = [];

        foreach ($this->fields($schema, $belongsTo) as $field) {
            $blocks[] = $this->control($field);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Fields that get a control, in schema order
     *
     * @param  array<int, string>  $belongsTo
     * @return array<int, Field>
     */
    public function fields(?Schema $schema, array $belongsTo = []): array
    {
        $candidates = $schema instanceof Schema
            ? array_values($schema->getAllFields())
            : [new Field(name: 'name', type: 'string', length: 255)];

        foreach ($belongsTo as $relation) {
            $candidates[] = new Field(name: mb_strtolower($relation).'_id', type: 'foreignId');
        }

        $fields = [];

        foreach ($candidates as $field) {
            if (isset($fields[$field->name]) || ! $this->supports($field)) {
                continue;
            }

            $fields[$field->name] = $field;
        }

        return array_values($fields);
    }

    /**
     * Kind of control used for a field: text, email, url, password, integer, decimal,
     * date, datetime, time, textarea, checkbox, select or multiselect
     */
    public function controlType(Field $field): string
    {
        $type = mb_strtolower($field->type);

        return match (true) {
            in_array($type, ['boolean', 'bool'], true) => 'checkbox',
            in_array($type, self::TEXTAREA_TYPES, true) => 'textarea',
            in_array($type, self::INTEGER_TYPES, true) => 'integer',
            in_array($type, self::DECIMAL_TYPES, true) => 'decimal',
            in_array($type, self::DATETIME_TYPES, true) => 'datetime',
            in_array($type, ['date', 'time', 'email', 'url', 'password'], true) => $type,
            $type === 'timetz' => 'time',
            $type === 'enum' => $this->optionValues($field) === [] ? 'text' : 'select',
            $type === 'set' => $this->optionValues($field) === [] ? 'text' : 'multiselect',
            default => 'text',
        };
    }

    /**
     * Allowed values of an enum or set field: its "values", else its "in:" validation rule
     *
     * @return array<int, string>
     */
    public function optionValues(Field $field): array
    {
        $values = $field->attributes['values'] ?? null;

        if (! is_array($values) || $values === []) {
            $values = [];

            foreach ($field->validationRules as $rule) {
                if (is_string($rule) && str_starts_with($rule, 'in:')) {
                    $values = str_getcsv(mb_substr($rule, 3), ',', '"', '\\');
                    break;
                }
            }
        }

        $options = [];

        foreach ($values as $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $options[] = (string) $value;
            }
        }

        return array_values(array_unique($options));
    }

    private function supports(Field $field): bool
    {
        return $field->isFillable()
            && PhpCode::isIdentifier($field->name)
            && ! in_array(mb_strtolower($field->type), self::UNSUPPORTED_TYPES, true);
    }

    private function control(Field $field): string
    {
        $type = $this->controlType($field);

        return match ($type) {
            'checkbox' => $this->checkbox($field),
            'textarea' => $this->textarea($field),
            'select' => $this->select($field, false),
            'multiselect' => $this->select($field, true),
            default => $this->input($field, $type),
        };
    }

    private function input(Field $field, string $type): string
    {
        $name = $field->name;
        $lowerType = mb_strtolower($field->type);

        $attributes = match ($type) {
            'integer' => ['type="number"', 'step="1"'],
            'decimal' => ['type="number"', 'step="'.$this->decimalStep($field).'"'],
            'datetime' => ['type="datetime-local"'],
            default => ['type="'.$type.'"'],
        };

        $attributes[] = 'class="form-control '.$this->invalidClass($name).'"';
        $attributes[] = 'id="'.$name.'"';
        $attributes[] = 'name="'.$name.'"';

        if ($type !== 'password') {
            $value = match ($type) {
                'date' => $this->dateValue($field, 'Y-m-d'),
                'datetime' => $this->dateValue($field, 'Y-m-d\TH:i'),
                default => $this->value($field),
            };
            $attributes[] = 'value="{{ '.$value.' }}"';
        }

        if ($lowerType === 'foreignid') {
            $attributes[] = 'min="1"';
        } elseif (str_starts_with($lowerType, 'unsigned')) {
            $attributes[] = 'min="0"';
        }

        if (in_array($type, ['text', 'email', 'url'], true) && $field->length !== null && $field->length > 0) {
            $attributes[] = 'maxlength="'.$field->length.'"';
        }

        if ($this->isRequired($field)) {
            $attributes[] = 'required';
        }

        return $this->group($field, ['<input '.implode(' ', $attributes).'>']);
    }

    private function textarea(Field $field): string
    {
        $name = $field->name;
        $property = '$model->'.$name;

        // JSON columns are cast to arrays by the generated model: show them as JSON text
        $value = in_array(mb_strtolower($field->type), ['json', 'jsonb'], true)
            ? 'old('.PhpCode::string($name).", isset({$property}) ? (is_string({$property}) ? {$property} : json_encode({$property}, JSON_PRETTY_PRINT)) : '')"
            : $this->value($field);

        $required = $this->isRequired($field) ? ' required' : '';

        return $this->group($field, [
            '<textarea class="form-control '.$this->invalidClass($name).'" id="'.$name.'" name="'.$name.'" rows="5"'.$required.'>{{ '.$value.' }}</textarea>',
        ]);
    }

    private function checkbox(Field $field): string
    {
        $name = $field->name;
        $checked = in_array($field->default, [true, 1, '1', 'true'], true) ? 'true' : 'false';

        return implode("\n", [
            '<div class="form-check mb-3">',
            // Unchecked boxes are not submitted: the hidden input sends 0 instead
            '    <input type="hidden" name="'.$name.'" value="0">',
            '    <input type="checkbox" class="form-check-input '.$this->invalidClass($name).'" id="'.$name.'" name="'.$name.'" value="1" @checked(old('.PhpCode::string($name).', $model->'.$name.' ?? '.$checked.'))>',
            '    <label class="form-check-label" for="'.$name.'">'.$this->label($name).'</label>',
            ...$this->error($name),
            '</div>',
        ]);
    }

    private function select(Field $field, bool $multiple): string
    {
        $name = $field->name;
        $key = PhpCode::string($name);
        $property = '$model->'.$name;
        $options = '$'.$this->variable($name, 'Options');
        $selected = '$'.$this->variable($name, 'Selected');
        $literal = $this->optionsLiteral($this->optionValues($field));

        $selectedValue = $multiple
            ? "array_map('strval', (array) old({$key}, isset({$property}) ? (is_array({$property}) ? {$property} : explode(',', (string) {$property})) : []))"
            : "[(string) old({$key}, {$property} ?? {$this->fallback($field)})]";

        $attributes = [
            'class="form-select '.$this->invalidClass($name).'"',
            'id="'.$name.'"',
            'name="'.$name.($multiple ? '[]' : '').'"',
        ];

        if ($multiple) {
            $attributes[] = 'multiple';
        } elseif ($this->isRequired($field)) {
            $attributes[] = 'required';
        }

        $lines = [
            '<?php',
            "    {$options} = {$literal};",
            "    {$selected} = {$selectedValue};",
            '?>',
            '<select '.implode(' ', $attributes).'>',
        ];

        if (! $multiple) {
            $lines[] = '    <option value="">-- Select --</option>';
        }

        $lines[] = "    @foreach ({$options} as \$option)";
        $lines[] = "        <option value=\"{{ \$option }}\" @selected(in_array(\$option, {$selected}, true))>{{ \$option }}</option>";
        $lines[] = '    @endforeach';
        $lines[] = '</select>';

        return $this->group($field, $lines);
    }

    /**
     * PHP expression giving the allowed values of a select
     *
     * Blade pre-processes the whole template (comments, component tags, @php blocks),
     * PHP code included. Values made of letters, digits, spaces, dots, dashes and
     * underscores are written as a plain array; any other value is written as JSON
     * with every character meaningful to Blade, HTML or PHP escaped.
     *
     * @param  array<int, string>  $values
     */
    private function optionsLiteral(array $values): string
    {
        $plain = true;

        foreach ($values as $value) {
            if (preg_match('/^[\p{L}\p{N}_ .\-]+$/u', $value) !== 1) {
                $plain = false;
                break;
            }
        }

        if ($plain) {
            return '['.implode(', ', array_map(fn (string $value): string => PhpCode::string($value), $values)).']';
        }

        $json = (string) json_encode(
            array_values($values),
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
        );

        // A flat list of strings has no JSON object: braces and at signs only occur inside the values
        // They are replaced by their JSON unicode escape (a backslash, "u00" and the hexadecimal code)
        $escapes = [];

        foreach (['{', '}', '@'] as $character) {
            $escapes[$character] = chr(92).'u00'.bin2hex($character);
        }

        $json = strtr($json, $escapes);

        return '(array) json_decode('.PhpCode::string($json).', true)';
    }

    /**
     * Step of a number input: 0.01 for a scale of 2, "any" when the scale is unknown
     */
    private function decimalStep(Field $field): string
    {
        $scale = $field->attributes['scale'] ?? null;

        if (! is_numeric($scale) || (int) $scale < 1 || (int) $scale > 20) {
            return 'any';
        }

        return '0.'.str_repeat('0', (int) $scale - 1).'1';
    }

    /**
     * Wrap a control with its label and its validation error
     *
     * @param  array<int, string>  $control
     */
    private function group(Field $field, array $control): string
    {
        $name = $field->name;

        return implode("\n", [
            '<div class="form-group mb-3">',
            '    <label for="'.$name.'">'.$this->label($name).'</label>',
            ...array_map(fn (string $line): string => '    '.$line, $control),
            ...$this->error($name),
            '</div>',
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function error(string $name): array
    {
        return [
            "    @error('{$name}')",
            '        <div class="invalid-feedback">{{ $message }}</div>',
            '    @enderror',
        ];
    }

    private function invalidClass(string $name): string
    {
        return "@error('{$name}') is-invalid @enderror";
    }

    private function label(string $name): string
    {
        $base = mb_strlen($name) > 3 && str_ends_with($name, '_id') ? mb_substr($name, 0, -3) : $name;

        return e(Str::headline($base));
    }

    private function variable(string $name, string $suffix): string
    {
        $camel = Str::camel($name);

        return (PhpCode::isIdentifier($camel) ? $camel : $name).$suffix;
    }

    /**
     * A field must be filled when it is not nullable and has no default value
     */
    private function isRequired(Field $field): bool
    {
        return ! $field->nullable && $field->default === null;
    }

    private function value(Field $field): string
    {
        return 'old('.PhpCode::string($field->name).', $model->'.$field->name.' ?? '.$this->fallback($field).')';
    }

    private function dateValue(Field $field, string $format): string
    {
        $property = '$model->'.$field->name;

        return 'old('.PhpCode::string($field->name).", isset({$property}) ? \\Illuminate\\Support\\Carbon::parse({$property})->format('{$format}') : '')";
    }

    /**
     * Value shown when there is neither old input nor a record: the schema default
     *
     * Only numbers and plain strings are used, anything else could not be
     * written safely inside a Blade echo.
     */
    private function fallback(Field $field): string
    {
        $default = $field->default;

        if (is_int($default) || (is_float($default) && is_finite($default))) {
            return PhpCode::scalar($default);
        }

        if (is_string($default) && preg_match('/^[A-Za-z0-9_ .\-]+$/', $default) === 1) {
            return PhpCode::string($default);
        }

        return "''";
    }
}
