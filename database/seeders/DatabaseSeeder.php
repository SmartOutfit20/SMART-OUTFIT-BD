<?php

namespace Database\Seeders;

use App\Models\Activity;
use App\Models\Entry;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::updateOrCreate(
            ['email' => 'admin@example.com'],
            ['name' => 'Admin User', 'role' => User::ROLE_ADMIN, 'password' => 'password'],
        );

        if ($user->entries()->exists()) {
            return;
        }

        mt_srand(42); // deterministic demo data

        $titles = [
            'sales' => ['Wholesale order', 'Retail batch', 'Subscription renewals', 'Partner invoice'],
            'marketing' => ['Campaign spend', 'Influencer payout', 'Email tooling', 'Event booth'],
            'operations' => ['Warehouse restock', 'Courier settlement', 'Equipment service', 'Packaging supplies'],
            'support' => ['Helpdesk licences', 'Training session', 'Refund batch', 'Escalation review'],
            'finance' => ['Tax filing', 'Vendor payment', 'Payroll run', 'Audit preparation'],
            'general' => ['Misc. expense', 'Office supplies', 'Team lunch'],
        ];
        $statuses = ['pending', 'active', 'completed', 'completed', 'completed'];

        for ($i = 0; $i < 70; $i++) {
            $category = array_rand($titles);
            $date = now()->subDays(mt_rand(0, 59))->startOfDay();
            $title = $titles[$category][array_rand($titles[$category])];

            $entry = Entry::create([
                'user_id' => $user->id,
                'title' => $title.' #'.mt_rand(100, 999),
                'category' => $category,
                'amount' => mt_rand(40, 2400) + mt_rand(0, 99) / 100,
                'status' => $statuses[array_rand($statuses)],
                'notes' => null,
                'entry_date' => $date->toDateString(),
            ]);

            $entry->forceFill(['created_at' => $date->copy()->addHours(mt_rand(8, 20)), 'updated_at' => $date->copy()->addHours(mt_rand(8, 20))])->saveQuietly();
        }

        $user->entries()->latest('entry_date')->limit(12)->get()->each(function (Entry $entry, int $i) use ($user) {
            Activity::record($user->id, 'entry.created', "Created entry “{$entry->title}”", $entry->status === 'pending' ? 'pending' : 'success', $entry->amount)
                ->forceFill(['created_at' => now()->subHours($i * 5 + 1), 'updated_at' => now()->subHours($i * 5 + 1)])
                ->saveQuietly();
        });
    }
}
