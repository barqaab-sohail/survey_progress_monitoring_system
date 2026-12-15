<?php

namespace Tests\Unit;

use App\Services\Mdb\ConductorReview;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MdbConductorReviewTest extends TestCase
{
    private function payload(): array
    {
        $rows = [];
        // Three wrong entries, including consecutive PVC and a terminal branch.
        foreach ([['transformer', 'hv', 'a', 'PVC 7/0.052'], ['s1', 'a', 'b', 'WASP'],
            ['s2', 'b', 'c', 'PVC 7/0.052'], ['s3', 'c', 'd', 'PVC 19/0.083'],
            ['s4', 'd', 'e', 'ANT'], ['s5', 'e', 'f', 'PVC 19/0.083'],
            ['cable', 'e', 'customer', 'PVC 7/0.052'], ['other', 'b', 'x', 'PVC 19/0.052']] as [$id, $from, $to, $code]) {
            $rows[] = ['SectionId' => $id, 'FeederId' => 'F', 'FromNodeId' => $from, 'ToNodeId' => $to,
                'PhaseConductorId' => $code, 'PhaseConductor2Id' => $code,
                'PhaseConductor3Id' => null, 'NeutralConductorId' => $code];
        }

        return ['tables' => ['InstSection' => $rows, 'Loads' => [['SectionId' => 's2']]],
            'provenance' => array_map(fn ($id) => ['section_id' => $id], ['s1', 's2', 's3', 's4', 's5', 'other'])];
    }

    public function test_only_two_codes_on_survey_sections_are_flagged_and_suggestions_follow_connections(): void
    {
        $service = new ConductorReview;
        $review = $service->inspect($this->payload(), ['ANT', 'WASP', 'PVC 19/0.052']);
        $this->assertSame(['s2', 's3', 's5'], array_column($review, 'section_id'));
        $this->assertSame('R/Y/N', $review[0]['phases']);
        $this->assertSame(['WASP'], array_column($review[0]['previous'], 'code'));
        $this->assertSame(['ANT'], array_column($review[0]['next'], 'code'));
        $this->assertSame(['WASP'], array_column($review[1]['previous'], 'code'));
        $this->assertSame(['ANT'], array_column($review[2]['previous'], 'code'));
        $this->assertSame([], $review[2]['next']);
    }

    public function test_confirmed_wasp_ant_ant_replacements_update_matching_fields_only(): void
    {
        $service = new ConductorReview;
        $payload = $this->payload();
        $options = ['WASP', 'ANT'];
        $review = $service->inspect($payload, $options);
        $inputs = array_combine(array_column($review, 'key'), ['WASP', 'ANT', 'ANT']);
        $actual = $service->apply($payload, $options, $inputs, true);
        $expected = $payload;
        foreach ([2 => 'WASP', 3 => 'ANT', 5 => 'ANT'] as $index => $code) {
            foreach (['PhaseConductorId', 'PhaseConductor2Id', 'NeutralConductorId'] as $field) {
                $expected['tables']['InstSection'][$index][$field] = $code;
            }
        }
        $this->assertSame($expected['tables'], $actual['tables']);
        $this->assertSame($payload['provenance'], $actual['provenance']);
        $this->assertSame(['WASP', 'ANT', 'ANT'], array_column($actual['conductor_corrections'], 'replacement'));
        $this->assertSame('PVC 7/0.052', $payload['tables']['InstSection'][2]['PhaseConductorId']);
    }

    public function test_missing_confirmation_missing_selection_invalid_codes_and_stale_keys_are_rejected(): void
    {
        $service = new ConductorReview;
        $payload = $this->payload();
        $options = ['WASP', 'ANT'];
        $inputs = array_fill_keys(array_column($service->inspect($payload, $options), 'key'), 'ANT');
        foreach ([[$inputs, false], [[], true], [array_fill_keys(array_keys($inputs), 'PVC 19/0.083'), true],
            [array_fill_keys(array_keys($inputs), 'UNKNOWN'), true], [$inputs + ['stale' => 'ANT'], true]] as [$values, $confirmed]) {
            try {
                $service->apply($payload, $options, $values, $confirmed);
                $this->fail('Invalid or unconfirmed replacements were accepted.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_unflagged_phase_and_absent_phases_are_preserved(): void
    {
        $payload = $this->payload();
        $payload['tables']['InstSection'][2]['PhaseConductor2Id'] = 'WASP';
        $service = new ConductorReview;
        $review = $service->inspect($payload, ['ANT', 'WASP']);
        $actual = $service->apply($payload, ['ANT', 'WASP'], array_fill_keys(array_column($review, 'key'), 'ANT'), true);
        $this->assertSame(['PhaseConductorId', 'NeutralConductorId'], $review[0]['fields']);
        $this->assertSame('WASP', $actual['tables']['InstSection'][2]['PhaseConductor2Id']);
        $this->assertNull($actual['tables']['InstSection'][2]['PhaseConductor3Id']);
    }

    public function test_generation_without_flagged_sections_needs_no_confirmation(): void
    {
        $payload = ['tables' => ['InstSection' => []], 'provenance' => []];
        $this->assertSame($payload, (new ConductorReview)->apply($payload, ['ANT'], [], false));
    }

    public function test_suggestions_ignore_table_order_and_other_feeders_with_matching_node_names(): void
    {
        $payload = $this->payload();
        $other = $payload['tables']['InstSection'][1];
        $other['SectionId'] = 'another-feeder';
        $other['FeederId'] = 'OTHER';
        $other['PhaseConductorId'] = $other['NeutralConductorId'] = 'DOG';
        $payload['tables']['InstSection'][] = $other;
        $payload['tables']['InstSection'] = array_reverse($payload['tables']['InstSection']);
        $payload['provenance'][] = ['section_id' => 'another-feeder'];
        $review = (new ConductorReview)->inspect($payload, ['ANT', 'WASP', 'DOG']);
        $item = collect($review)->firstWhere('section_id', 's2');
        $this->assertSame(['WASP'], array_column($item['previous'], 'code'));
        $this->assertSame(['ANT'], array_column($item['next'], 'code'));
    }
}
