<?php

namespace Database\Seeders;

use App\Models\SiteSetting;
use Illuminate\Database\Seeder;

/**
 * League-wide settings. Never overwrites a value an administrator has changed.
 *
 * (The shared scoring passkey that used to live here was retired in v1.1 —
 * scoring now needs a signed-in account with scoring permissions.)
 */
class SiteSettingSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            'league_name'    => 'Royal Champions League',
            'governing_body' => 'Village Cricket Council',
            'contact_email'  => 'info@rcl.local',
            'default_overs'  => '10',
            'ball_fraction'  => '0.17',
        ];

        foreach ($settings as $key => $value) {
            if (SiteSetting::where('key', $key)->exists()) {
                continue;
            }
            SiteSetting::set($key, $value);
        }

        // The old passkey has no use any more; don't leave a credential lying around.
        SiteSetting::where('key', 'scoring_secret_key')->delete();

        if (! SiteSetting::get('meeting_content')) {
            SiteSetting::set('meeting_content', $this->meetingNotice());
        }

        $this->command?->info('✅ Site settings seeded.');
    }

    private function meetingNotice(): string
    {
        return <<<'HTML'
<h2 style="color:#0F5230;">📢 RCL — Notice Board</h2>
<p>Live scoring runs entirely from the <strong>RCL mobile app</strong>. Match officials should:</p>
<ol>
  <li>Sign in to the app with the Scorer account the VCC office created for you.</li>
  <li>Open <strong>Score a match</strong> and pick the fixture.</li>
  <li>Record the toss, announce the line-up or tap <strong>Skip</strong>, then pick the openers.</li>
  <li>Score ball by ball. The app keeps working with no signal and syncs every ball when it reconnects.</li>
  <li>Tap <strong>Finalize Match</strong> when play ends — stats and the points table update immediately.</li>
</ol>
HTML;
    }
}
