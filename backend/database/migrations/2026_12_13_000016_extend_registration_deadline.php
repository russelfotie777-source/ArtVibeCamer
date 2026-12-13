<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $deadline = Carbon::parse('2027-02-20 23:59:59', 'Africa/Douala')->utc();

        DB::table('categories')
            ->whereNull('deleted_at')
            ->update([
                'registration_closes_at' => $deadline,
                'updated_at' => now(),
            ]);

        DB::table('settings')
            ->where('key', 'registration_window')
            ->update([
                'value' => 'Du 10 octobre 2026 au 20 février 2027',
                'updated_at' => now(),
            ]);

        Cache::forget('settings.all');
    }

    public function down(): void
    {
        $extendedDeadline = Carbon::parse('2027-02-20 23:59:59', 'Africa/Douala')->utc();
        $previousDeadline = Carbon::parse('2026-11-30 23:59:59', 'Africa/Douala')->utc();

        DB::table('categories')
            ->whereNull('deleted_at')
            ->where('registration_closes_at', $extendedDeadline)
            ->update([
                'registration_closes_at' => $previousDeadline,
                'updated_at' => now(),
            ]);

        DB::table('settings')
            ->where('key', 'registration_window')
            ->where('value', 'Du 10 octobre 2026 au 20 février 2027')
            ->update([
                'value' => 'Du 10 octobre au 30 novembre 2026',
                'updated_at' => now(),
            ]);

        Cache::forget('settings.all');
    }
};
