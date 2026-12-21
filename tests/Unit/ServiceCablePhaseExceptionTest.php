<?php

namespace Tests\Unit;

use App\Services\Mdb\ServiceCableService;
use PHPUnit\Framework\TestCase;

class ServiceCablePhaseExceptionTest extends TestCase
{
    public function test_exception_requires_observed_phases_reason_and_three_phase_consumer_category(): void
    {
        $service = new ServiceCableService;
        foreach (['rl', 'lc', 'si', 'li', 'pb', 'ag'] as $category) {
            foreach (['R', 'Y', 'B', 'RY', 'RB', 'YB'] as $phase) {
                $cable = ['category' => $category, 'phase' => $phase];
                $this->assertNotNull($service->phaseError($cable, ['R', 'Y', 'B']));
                $cable['phase_exception'] = true;
                $this->assertNotNull($service->phaseError($cable, ['R', 'Y', 'B']));
                $cable['phase_exception_reason'] = 'Observed supply confirmed; equal load allocation.';
                $this->assertNull($service->phaseError($cable, str_split($phase)));
                $this->assertNotNull($service->phaseError($cable, []));
            }
            $this->assertNull($service->phaseError(['category' => $category, 'phase' => 'RYB'], ['R', 'Y', 'B']));
        }
        foreach (['rs', 'sc', 'st', 'pv'] as $category) {
            $this->assertNotNull($service->phaseError(['category' => $category, 'phase' => 'R', 'phase_exception' => true,
                'phase_exception_reason' => 'Observed'], ['R']));
        }
        $this->assertNotNull($service->phaseError(['category' => 'rl', 'phase' => 'RYB', 'phase_exception' => true,
            'phase_exception_reason' => 'Observed'], ['R', 'Y', 'B']));
    }
}
