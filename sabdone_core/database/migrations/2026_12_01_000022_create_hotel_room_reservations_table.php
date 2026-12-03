<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotel_rooms', function (Blueprint $table) {
            $table->unsignedInteger('total_rooms')->default(0)->after('inventory');
        });
        DB::table('hotel_rooms')->update(['total_rooms' => DB::raw('inventory')]);

        Schema::create('hotel_room_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('hotel_room_id')->constrained()->cascadeOnDelete();
            $table->date('check_in');
            $table->date('check_out');
            $table->unsignedSmallInteger('guests');
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->string('status', 24)->default('pending')->index();
            $table->timestamp('hold_expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['hotel_room_id', 'check_in', 'check_out', 'status'], 'hotel_room_reservation_dates_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_room_reservations');
        Schema::table('hotel_rooms', function (Blueprint $table) {
            $table->dropColumn('total_rooms');
        });
    }
};
