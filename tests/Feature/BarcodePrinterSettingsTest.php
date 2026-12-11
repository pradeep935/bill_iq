<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class BarcodePrinterSettingsTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    private const URL = '/app/inventory/barcode-printer-settings';

    protected function setUp(): void
    {
        parent::setUp();

        $business = DB::table('companies')->insertGetId(['name' => 'Label Co']);
        $user = $this->createAccessibleUser($business, ['role_id' => 2, 'status' => 'active', 'is_active' => 1]);
        $this->actingAs($user)->withSession(['business_id' => $business]);
    }

    public function test_a_roll_can_have_two_three_or_four_stickers_in_a_row(): void
    {
        foreach ([2, 3, 4] as $across) {
            // 32 mm stickers with 2 mm gaps need exactly 34 x count - 2 mm.
            $this->putJson(self::URL, $this->roll($across, 34 * $across - 2))->assertOk();
            $this->getJson(self::URL)->assertJsonPath('settings.across', $across);
            $this->putJson(self::URL, $this->roll($across, 34 * $across - 3))->assertUnprocessable();
        }

        $this->putJson(self::URL, $this->roll(5, 500))->assertUnprocessable();
    }

    public function test_settings_without_a_count_still_mean_three(): void
    {
        $old = $this->roll(3, 101.6);
        unset($old['across']);

        $this->putJson(self::URL, $old)->assertOk();
        $this->putJson(self::URL, ['rollWidth' => 90] + $old)->assertUnprocessable();
    }

    private function roll(int $across, float $rollWidth): array
    {
        return [
            'size' => 'custom', 'paper' => 'roll3', 'width' => 32, 'height' => 25,
            'rollWidth' => $rollWidth, 'columnGap' => 2, 'leftOffset' => 0, 'across' => $across,
        ];
    }
}
