<?php

namespace App\Modules\FieldOps\Services;

/**
 * The SOP / form schema shared by Laravel, Vue and Flutter (REQ-SOP-005). The server is the final validator.
 *
 * Shape:
 *   { "sections": [ { "key", "title": {ar,en}, "fields": [ Field ], repeat?: "products" } ], "alerts": [ Alert ] }
 *   Field: { key, type, label: {ar,en}, required?, help?, min?, max?, max_length?, pattern?, options?: [{value, label}],
 *            items?: [{value, label}] (checklist), category? (photo: before|after|other), min_count?, max_count?,
 *            show_if?: { field, equals | in | not_equals } }
 *   Alert: { key, field, op: lt|lte|gt|gte|eq|neq|in, value, severity: low|medium|high, message: {ar,en} }
 *
 * Supported types (REQ-SOP-001 subset for Phase 3): text, number, currency, yes_no, single_choice, multiple_choice,
 * date, time, photo, rating, checklist, barcode. Video, signature and geolocation follow later.
 *
 * A section with `repeat: "products"` is asked once per product on the task (REQ-SOP-001 product groups). `expand()` turns it
 * into plain sections with keys like `shelf_price__p42` before anyone sees the form, so every client (including app versions
 * already on phones) renders and answers it as ordinary fields.
 */
class FormSchema
{
    public const TYPES = ['text', 'number', 'currency', 'yes_no', 'single_choice', 'multiple_choice', 'date', 'time', 'photo', 'rating', 'checklist', 'barcode'];

    public const PHOTO_CATEGORIES = ['before', 'after', 'other'];

    /** Room for the `__p<product id>` suffix inside the 60-character key limit. */
    private const REPEATED_KEY_MAX = 40;

    /**
     * Writes product sections out once per product. Without products the section is asked once, for the shelf as a whole.
     *
     * @param  list<array{id:int, name:string}>  $products
     */
    public function expand(array $schema, array $products): array
    {
        $sections = [];
        $repeated = [];
        foreach ($schema['sections'] ?? [] as $section) {
            $repeats = ($section['repeat'] ?? null) === 'products';
            unset($section['repeat']);
            if (! $repeats || ! $products) {
                $sections[] = $section;

                continue;
            }
            $keys = array_column($section['fields'], 'key');
            $repeated = array_merge($repeated, $keys);
            foreach ($products as $p) {
                $copy = $section;
                $copy['key'] = self::productKey($section['key'] ?? 'products', $p['id']);
                $copy['title'] = ['ar' => $p['name'], 'en' => $p['name'], 'ku' => $p['name']];
                foreach ($copy['fields'] as &$f) {
                    $f['key'] = self::productKey($f['key'], $p['id']);
                    // The label carries the product too: correction lists show fields without their section title.
                    $f['label'] = array_map(fn ($l) => "$l — {$p['name']}", $f['label']);
                    if (isset($f['show_if']) && in_array($f['show_if']['field'], $keys, true)) {
                        $f['show_if']['field'] = self::productKey($f['show_if']['field'], $p['id']);
                    }
                }
                unset($f);
                $sections[] = $copy;
            }
        }
        $alerts = [];
        foreach ($schema['alerts'] ?? [] as $a) {
            if (! in_array($a['field'], $repeated, true)) {
                $alerts[] = $a;

                continue;
            }
            foreach ($products as $p) {
                $alerts[] = ['key' => self::productKey($a['key'], $p['id']), 'field' => self::productKey($a['field'], $p['id'])]
                    + (isset($a['message']) ? ['message' => array_map(fn ($m) => "$m — {$p['name']}", $a['message'])] : []) + $a;
            }
        }

        return ['sections' => $sections, 'alerts' => $alerts] + $schema;
    }

    public static function productKey(string $key, int $productId): string
    {
        return $key.'__p'.$productId;
    }

    /** Authoring check: returns a list of "path: problem" strings, empty when valid. */
    public function schemaErrors(array $schema): array
    {
        $errors = [];
        $keys = [];
        $perProduct = [];
        if (! isset($schema['sections']) || ! is_array($schema['sections']) || $schema['sections'] === []) {
            return ['sections: at least one section is required'];
        }
        foreach ($schema['sections'] as $si => $section) {
            if (! is_array($section['fields'] ?? null) || $section['fields'] === []) {
                $errors[] = "sections.$si.fields: at least one field is required";

                continue;
            }
            if (! in_array($section['repeat'] ?? null, [null, 'products'], true)) {
                $errors[] = "sections.$si.repeat: only products";
            }
            foreach ($section['fields'] as $fi => $f) {
                $path = "sections.$si.fields.$fi";
                $key = $f['key'] ?? null;
                if (is_string($key) && isset($section['repeat'])) {
                    $perProduct[$key] = $si;
                    if (strlen($key) > self::REPEATED_KEY_MAX) {
                        $errors[] = "$path.key: at most ".self::REPEATED_KEY_MAX.' characters in a product section';
                    }
                }
                if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key)) {
                    $errors[] = "$path.key: lowercase letters, digits and _ only";
                } elseif (isset($keys[$key])) {
                    $errors[] = "$path.key: duplicate key $key";
                }
                $keys[$key] = $f;
                if (! in_array($f['type'] ?? null, self::TYPES, true)) {
                    $errors[] = "$path.type: unsupported";
                }
                if (empty($f['label']['ar'])) {
                    $errors[] = "$path.label.ar: required";
                }
                if (in_array($f['type'] ?? null, ['single_choice', 'multiple_choice'], true) && empty($f['options'])) {
                    $errors[] = "$path.options: required for choices";
                }
                if (($f['type'] ?? null) === 'checklist' && empty($f['items'])) {
                    $errors[] = "$path.items: required for checklist";
                }
                if (($f['type'] ?? null) === 'photo' && ! in_array($f['category'] ?? 'other', self::PHOTO_CATEGORIES, true)) {
                    $errors[] = "$path.category: before, after or other";
                }
                if (isset($f['pattern']) && @preg_match('/'.str_replace('/', '\/', $f['pattern']).'/u', '') === false) {
                    $errors[] = "$path.pattern: invalid regular expression";
                }
            }
        }
        foreach ($this->fields($schema) as $f) {
            if (isset($f['show_if']) && ! isset($keys[$f['show_if']['field'] ?? ''])) {
                $errors[] = "{$f['key']}.show_if: unknown field";
            } elseif (isset($f['show_if'], $perProduct[$f['show_if']['field']]) && ($perProduct[$f['key']] ?? null) !== $perProduct[$f['show_if']['field']]) {
                $errors[] = "{$f['key']}.show_if: a per-product question can only control its own section";
            }
        }
        foreach ($schema['alerts'] ?? [] as $ai => $a) {
            if (! isset($keys[$a['field'] ?? ''])) {
                $errors[] = "alerts.$ai.field: unknown field";
            }
        }

        return $errors;
    }

    /** @return list<array> every field, in order */
    public function fields(array $schema): array
    {
        return array_merge(...array_map(fn ($s) => $s['fields'] ?? [], $schema['sections'] ?? [[]]));
    }

    public function visible(array $field, array $answers): bool
    {
        $c = $field['show_if'] ?? null;
        if (! $c) {
            return true;
        }
        $v = $answers[$c['field']] ?? null;

        return match (true) {
            array_key_exists('equals', $c) => $v === $c['equals'],
            array_key_exists('not_equals', $c) => $v !== $c['not_equals'],
            array_key_exists('in', $c) => in_array($v, (array) $c['in'], true),
            default => true,
        };
    }

    /**
     * Submission check (REQ-EVD-006): every visible required field answered and valid; photo fields meet their counts.
     *
     * @param  array<string,int>  $photoCounts  count of current photos per photo field key
     * @return array<string,string> field key => error code
     */
    public function answerErrors(array $schema, array $answers, array $photoCounts): array
    {
        $errors = [];
        foreach ($this->fields($schema) as $f) {
            $key = $f['key'];
            if (! $this->visible($f, $answers)) {
                continue;
            }
            if ($f['type'] === 'photo') {
                $n = $photoCounts[$key] ?? 0;
                $min = (int) ($f['min_count'] ?? (! empty($f['required']) ? 1 : 0));
                if ($n < $min) {
                    $errors[$key] = 'photos_missing';
                } elseif (isset($f['max_count']) && $n > $f['max_count']) {
                    $errors[$key] = 'too_many_photos';
                }

                continue;
            }
            $v = $answers[$key] ?? null;
            if ($v === null || $v === '' || $v === []) {
                if (! empty($f['required'])) {
                    $errors[$key] = 'required';
                }

                continue;
            }
            $problem = $this->valueError($f, $v);
            if ($problem) {
                $errors[$key] = $problem;
            }
        }

        return $errors;
    }

    /** Answers kept for submission: only known, visible, non-photo fields. */
    public function clean(array $schema, array $answers): array
    {
        $out = [];
        foreach ($this->fields($schema) as $f) {
            if ($f['type'] !== 'photo' && array_key_exists($f['key'], $answers) && $this->visible($f, $answers)) {
                $out[$f['key']] = $answers[$f['key']];
            }
        }

        return $out;
    }

    /** Rule-based alerts (REQ-SOP-006). @return list<array{key:string, severity:string, field:string, value:mixed}> */
    public function alerts(array $schema, array $answers): array
    {
        $hits = [];
        foreach ($schema['alerts'] ?? [] as $a) {
            $v = $answers[$a['field']] ?? null;
            if ($v === null) {
                continue;
            }
            $t = $a['value'] ?? null;
            $hit = match ($a['op'] ?? 'eq') {
                'lt' => is_numeric($v) && $v < $t, 'lte' => is_numeric($v) && $v <= $t,
                'gt' => is_numeric($v) && $v > $t, 'gte' => is_numeric($v) && $v >= $t,
                'eq' => $v === $t, 'neq' => $v !== $t, 'in' => in_array($v, (array) $t, true),
                default => false,
            };
            if ($hit) {
                $hits[] = ['key' => $a['key'], 'severity' => $a['severity'] ?? 'medium', 'field' => $a['field'], 'value' => $v, 'message' => $a['message'] ?? null];
            }
        }

        return $hits;
    }

    private function valueError(array $f, mixed $v): ?string
    {
        switch ($f['type']) {
            case 'number':
            case 'currency':
            case 'rating':
                if (! is_int($v) && ! is_float($v)) {
                    return 'not_a_number';
                }
                if ($f['type'] === 'currency' && (! is_int($v) || $v < 0)) {
                    return 'invalid_amount';   // whole IQD (ADR-004)
                }
                $min = $f['min'] ?? ($f['type'] === 'rating' ? 1 : null);
                $max = $f['max'] ?? ($f['type'] === 'rating' ? 5 : null);
                if (($min !== null && $v < $min) || ($max !== null && $v > $max)) {
                    return 'out_of_range';
                }

                return null;
            case 'yes_no':
                return is_bool($v) ? null : 'invalid_choice';
            case 'single_choice':
                return in_array($v, array_column($f['options'], 'value'), true) ? null : 'invalid_choice';
            case 'multiple_choice':
            case 'checklist':
                $allowed = array_column($f['type'] === 'checklist' ? $f['items'] : $f['options'], 'value');
                if (! is_array($v) || array_diff($v, $allowed)) {
                    return 'invalid_choice';
                }
                if ($f['type'] === 'checklist' && ! empty($f['required']) && count(array_unique($v)) < count($allowed)) {
                    return 'checklist_incomplete';
                }

                return null;
            case 'date':
                return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? null : 'invalid_date';
            case 'time':
                return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? null : 'invalid_time';
            default:   // text, barcode
                if (! is_string($v)) {
                    return 'invalid_text';
                }
                if (mb_strlen($v) > ($f['max_length'] ?? 2000)) {
                    return 'too_long';
                }
                if (isset($f['pattern']) && ! preg_match('/'.str_replace('/', '\/', $f['pattern']).'/u', $v)) {
                    return 'invalid_format';
                }

                return null;
        }
    }
}
