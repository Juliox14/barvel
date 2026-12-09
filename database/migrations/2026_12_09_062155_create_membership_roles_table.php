<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->timestamps();

            $table->unique(['membership_id', 'role']);
        });

        $barberMemberships = DB::table('memberships')
            ->join('barbers', function ($join): void {
                $join->on('barbers.barbershop_id', '=', 'memberships.barbershop_id')
                    ->on('barbers.user_id', '=', 'memberships.user_id');
            })
            ->whereIn('memberships.role', ['owner', 'admin'])
            ->select('memberships.id')
            ->distinct()
            ->get();

        $timestamp = now();

        foreach ($barberMemberships as $membership) {
            DB::table('membership_roles')->insertOrIgnore([
                'membership_id' => $membership->id,
                'role' => 'barber',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_roles');
    }
};
