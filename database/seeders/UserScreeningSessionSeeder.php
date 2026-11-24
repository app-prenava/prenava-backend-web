<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\UserScreeningSession;
use App\Models\ScreeningCategory;

class UserScreeningSessionSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $targetUsers = User::whereIn('email', ['hamil@prenava.com', 'fadilyasfathuris62@gmail.com'])
            ->orWhere('role', 'ibu_hamil')
            ->get();

        $category = ScreeningCategory::where('slug', 'balanced')->first();
        if (!$category) {
            $this->command->warn('ScreeningCategory "balanced" not found.');
            return;
        }

        foreach ($targetUsers as $user) {
            $existing = UserScreeningSession::where('user_id', $user->user_id)->first();
            if (!$existing) {
                UserScreeningSession::create([
                    'user_id' => $user->user_id,
                    'version' => 'v1',
                    'dimension_scores_json' => [
                        'literacy'  => 85,
                        'nutrition' => 80,
                        'mental'    => 75,
                        'anc'       => 90,
                    ],
                    'primary_category_slug' => 'balanced',
                    'secondary_categories_json' => ['nutrition_risk'],
                    'recommended_features_json' => $category->recommended_features_json,
                    'completed_at' => $now,
                ]);

                if (empty($user->category)) {
                    $user->category = 'balanced';
                    $user->save();
                }
            }
        }

        $this->command->info('Seeded user screening sessions successfully.');
    }
}
