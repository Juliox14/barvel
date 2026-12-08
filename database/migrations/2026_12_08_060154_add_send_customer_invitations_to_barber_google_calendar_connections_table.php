<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('barber_google_calendar_connections', function (Blueprint $table): void {
            $table->boolean('send_customer_invitations')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('barber_google_calendar_connections', function (Blueprint $table): void {
            $table->dropColumn('send_customer_invitations');
        });
    }
};
