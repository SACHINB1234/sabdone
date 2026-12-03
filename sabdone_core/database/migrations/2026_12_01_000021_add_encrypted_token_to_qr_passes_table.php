<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qr_passes', function (Blueprint $table) {
            $table->text('token_encrypted')->nullable();
            $table->unique('booking_id');
        });
    }

    public function down(): void
    {
        Schema::table('qr_passes', function (Blueprint $table) {
            $table->dropUnique(['booking_id']);
            $table->dropColumn('token_encrypted');
        });
    }
};
