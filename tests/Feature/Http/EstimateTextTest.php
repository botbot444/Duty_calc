<?php

namespace Tests\Feature\Http;

use App\Support\EstimateText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Engine messages are saved in English with their values; the result page shows them in the trader's language. */
class EstimateTextTest extends TestCase
{
    public static function messages(): array
    {
        return [
            'countries' => ['Only charges in Zambia are shown. Charges in DR Congo are not included.',
                'Amalipilo fye mu Zambia eyalangishiwa. Amalipilo mu DR Congo tayabikwamo.'],
            'display rate, brackets in the source' => [
                'USD amounts are converted from ZMW at USD 1 = ZMW 21.64700000 (Live rate (ExchangeRate-API / Frankfurter), from 2026-12-15).',
                'USD imitantikile yapilibulwa ukufuma ku ZMW pa USD 1 = ZMW 21.64700000 (Live rate (ExchangeRate-API / Frankfurter), ukufuma 2026-12-15).'],
            'input rate' => ['Converted at USD 1 = ZMW 26.50 (Test, from 2026-01-01).',
                'Ukupilibulwa pa USD 1 = ZMW 26.50 (Test, ukufuma mu 2026-01-01).'],
            'no values' => ['Charged on the value of the goods (FOB), converted to ZMW.',
                'Ukulipilwa pa mutengo wa fipe (FOB), ukupilibulwa ku ZMW.'],
            'value parts' => ['Charged on the value of the goods + freight, converted to ZMW.',
                'Ukulipilwa pa umutengo wa fipe + amalipilo yakutwala ifipe ukwaluka mu ZMW.'],
            'unit and charge' => ['Enter the quantity in kilograms (kg): the Export duty is charged per kg.',
                'Lembeni quantity mu ma ama kilogramu (kg): umusonko wa Umusonko wa kutwala kunse ulipilwa cila kg.'],
            'unit label with brackets' => ['The quantity in units (pieces) (u) must be more than 0.',
                'Ubingi mu ma ubwingi bwa fipe (u) bufwile ukuba ubukulu ucila pali 0.'],
            'not a known message' => ['Something new.', 'Something new.'],
        ];
    }

    #[DataProvider('messages')]
    public function test_messages_are_translated_with_their_values(string $english, string $bemba): void
    {
        $this->assertSame($english, EstimateText::translate($english));

        app()->setLocale('bem');
        $this->assertSame($bemba, EstimateText::translate($english));
    }

    public function test_every_engine_message_with_values_has_a_template_in_the_bemba_file(): void
    {
        $bemba = json_decode(file_get_contents(lang_path('bem.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (EstimateText::TEMPLATES as $template) {
            $this->assertArrayHasKey($template, $bemba);
        }

        // Each "…{$value}…" message in the engine, with its values swapped for a sample, must match a template.
        preg_match_all('/(?:unsupported|missingInput|assume)\((?:\'\w+\', |\$field, )?"([^"]+)"\)/', file_get_contents(app_path('Services/Estimate/EstimateService.php')), $found);
        $this->assertGreaterThan(15, count($found[1]));
        app()->setLocale('bem');
        foreach ($found[1] as $source) {
            $message = preg_replace_callback('/\{\$([^}]+)\}/', fn ($m) => match (true) {
                $m[1] === 'field' => 'freight',
                $m[1] === 'label' => 'Freight',
                str_contains($m[1], 'unit->label') => 'kilograms',
                str_contains($m[1], 'label()') => 'Customs duty',
                $m[1] === 'needed' => 'Excise duty',
                $m[1] === 'today', $m[1] === 'ended', str_contains($m[1], 'toDateString') => '2026-01-01',
                $m[1] === 'currency', str_contains($m[1], 'specific_currency') => 'USD',
                str_contains($m[1], 'rate_to_zmw') => '26.50',
                $m[1] === 'hs', str_contains($m[1], 'hs_code') => '17019900',
                str_contains($m[1], 'unit->value') => 'kg',
                default => 'CAT-0001',
            }, $source);
            $this->assertNotSame($message, EstimateText::translate($message), $source);
        }
    }

    public function test_an_unknown_address_shows_the_not_found_page_in_the_chosen_language(): void
    {
        $this->withSession(['locale' => 'bem'])->get('/no-such-page')->assertNotFound()->assertSee('Tacisangilwe');
        $this->getJson('/api/no-such-endpoint')->assertNotFound()->assertHeader('content-type', 'application/json');
    }
}
