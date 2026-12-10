<?php

namespace Tests\Unit;

use App\Modules\FieldOps\Services\FormSchema;
use PHPUnit\Framework\TestCase;

/** Covers REQ-SOP-002, REQ-SOP-005, REQ-SOP-006. The rules the server enforces for the shared form schema. */
class FormSchemaTest extends TestCase
{
    private function schema(): array
    {
        return ['sections' => [['key' => 's', 'title' => ['ar' => 'س'], 'fields' => [
            ['key' => 'promo', 'type' => 'yes_no', 'label' => ['ar' => 'عرض؟'], 'required' => true],
            ['key' => 'details', 'type' => 'text', 'label' => ['ar' => 'تفاصيل'], 'required' => true, 'show_if' => ['field' => 'promo', 'equals' => true]],
            ['key' => 'price', 'type' => 'currency', 'label' => ['ar' => 'السعر'], 'required' => true, 'min' => 0],
            ['key' => 'code', 'type' => 'barcode', 'label' => ['ar' => 'باركود'], 'pattern' => '^[0-9]{8,13}$'],
            ['key' => 'when', 'type' => 'time', 'label' => ['ar' => 'الوقت']],
            ['key' => 'pic', 'type' => 'photo', 'label' => ['ar' => 'صورة'], 'category' => 'after', 'min_count' => 2],
        ]]], 'alerts' => [['key' => 'cheap', 'field' => 'price', 'op' => 'lt', 'value' => 500, 'severity' => 'high']]];
    }

    public function test_conditional_required_types_and_photo_counts(): void
    {
        $f = new FormSchema;
        $this->assertSame([], $f->schemaErrors($this->schema()));
        $this->assertSame(['promo' => 'required', 'price' => 'required', 'pic' => 'photos_missing'], $f->answerErrors($this->schema(), [], ['pic' => 1]));
        $this->assertSame(['details' => 'required'], $f->answerErrors($this->schema(), ['promo' => true, 'price' => 1000], ['pic' => 2]));
        $this->assertSame([], $f->answerErrors($this->schema(), ['promo' => false, 'price' => 1000], ['pic' => 2]));   // hidden field not required
        $this->assertSame(
            ['promo' => 'invalid_choice', 'price' => 'invalid_amount', 'code' => 'invalid_format', 'when' => 'invalid_time'],
            $f->answerErrors($this->schema(), ['promo' => 'yes', 'price' => 99.5, 'code' => 'ABC', 'when' => '25:00'], ['pic' => 2])
        );
        $this->assertSame(['promo' => false, 'price' => 300], $f->clean($this->schema(), ['promo' => false, 'details' => 'x', 'price' => 300, 'evil' => 1]));
        $this->assertSame('cheap', $f->alerts($this->schema(), ['price' => 300])[0]['key']);
        $this->assertSame([], $f->alerts($this->schema(), ['price' => 900]));
    }

    public function test_authoring_errors(): void
    {
        $f = new FormSchema;
        $bad = $this->schema();
        $bad['sections'][0]['fields'][1]['show_if']['field'] = 'ghost';
        $bad['sections'][0]['fields'][3]['pattern'] = '([';
        $bad['alerts'][0]['field'] = 'nothing';
        $this->assertSame(['sections.0.fields.3.pattern: invalid regular expression', 'details.show_if: unknown field', 'alerts.0.field: unknown field'], $f->schemaErrors($bad));
        $this->assertSame(['sections: at least one section is required'], $f->schemaErrors(['sections' => []]));
    }
}
