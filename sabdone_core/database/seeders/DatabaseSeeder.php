<?php

namespace Database\Seeders;

use App\Models\Destination;
use App\Models\DestinationNearby;
use App\Models\Hotel;
use App\Models\HotelRoom;
use App\Models\PaymentGateway;
use App\Models\PromoCode;
use App\Models\TempleEmployee;
use App\Models\TempleSlot;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            'super_admin' => ['SabDone Super Admin', 'admin@sabdone.com'],
            'admin' => ['Operations Admin', 'admin-ops@sabdone.com'],
            'cms' => ['CMS Editor', 'cms@sabdone.com'],
            'seo' => ['SEO Manager', 'seo@sabdone.com'],
            'qc' => ['Quality Reviewer', 'qc@sabdone.com'],
            'bdm' => ['Business Development', 'bdm@sabdone.com'],
            'zonal_officer' => ['Zonal Officer', 'zone@sabdone.com'],
            'hotel_owner' => ['Demo Hotel Owner', 'hotel@sabdone.com'],
            'temple_admin' => ['Temple Administrator', 'temple@sabdone.com'],
            'gate_scanner' => ['Gate Scanner', 'scanner@sabdone.com'],
            'support_agent' => ['Support Agent', 'support@sabdone.com'],
            'customer' => ['Demo Customer', 'customer@sabdone.com'],
        ];
        $password = (string) env('SEED_ADMIN_PASSWORD', 'Admin@123');
        if (app()->environment('production') && (strlen($password) < 16 || hash_equals('Admin@123', $password))) {
            throw new \RuntimeException('Set a unique SEED_ADMIN_PASSWORD of at least 16 characters before seeding production.');
        }
        $rolesToSeed = app()->environment('production')
            ? ['super_admin' => $roles['super_admin']]
            : $roles;
        foreach ($rolesToSeed as $role => [$name, $email]) {
            $user = User::updateOrCreate(['email' => $email], [
                'name' => $name,
                'role' => $role,
                'password' => $password,
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            Wallet::firstOrCreate(['user_id' => $user->id]);
        }

        foreach (['cashfree', 'razorpay', 'phonepe', 'easebuzz', 'payu'] as $provider) {
            PaymentGateway::firstOrCreate(['provider' => $provider], [
                'is_active' => false,
                'is_configured' => false,
                'public_settings' => [],
            ]);
        }

        $places = [
            ['Khatushyam Mandir', 'khatushyam-mandir', 'temple', 27.3643, 75.4025, 'SIK', 'SBR', 'LIVE YATRA', 'An enduring pilgrimage destination in Rajasthan, revered for the devotion to Shyam Baba. Explore darshan planning, nearby stays, and practical travel guidance in one place.', 'photo-1606293926075-69a00dbfde81'],
            ['Vaishno Devi', 'vaishno-devi', 'temple', 33.0307, 74.9490, 'IXJ', 'SVDK', 'PRIORITY', 'Plan a thoughtful journey to the sacred shrine in the Trikuta hills. Find verified local stays, nearby transport information, and current visitor guidance.', 'photo-1548013146-72479768bada'],
            ['Shirdi Sai Baba', 'shirdi-sai-baba', 'temple', 19.7669, 74.4774, 'SAG', 'SNSI', 'POPULAR', 'Visit the shrine of Sai Baba with helpful trip planning, accommodation discovery, and clear guidance for your time in Shirdi.', 'photo-1605640840605-14ac1855827b'],
            ['Tirupati Balaji', 'tirupati-balaji', 'temple', 13.6830, 79.3470, 'TIR', 'TPTY', 'DARSHAN', 'A guide to planning a visit to Lord Venkateswara at Tirumala, including nearby points of interest and travel connections.', 'photo-1545126178-862cdb469409'],
            ['Shimla', 'shimla', 'hill_station', 31.1048, 77.1734, 'SLV', 'SML', 'ESCAPE', 'Discover the mountain air, colonial-era streets, and scenic walks of Shimla. Compare local stays and shape a relaxed Himalayan break.', 'photo-1470770841072-f978cf4d019e'],
            ['Manali', 'manali', 'hill_station', 32.2396, 77.1887, 'KUU', 'KUU', 'NEW', 'Find your way to alpine scenery, riverside trails, and welcoming mountain stays in Manali and the surrounding Kullu valley.', 'photo-1519681393784-d120267933ba'],
        ];

        foreach ($places as [$name, $slug, $category, $lat, $lng, $airport, $rail, $badge, $bio, $photo]) {
            $destination = Destination::updateOrCreate(['slug' => $slug], [
                'name' => $name,
                'category' => $category,
                'latitude' => $lat,
                'longitude' => $lng,
                'nearest_airport_code' => $airport,
                'nearest_railway_code' => $rail,
                'priority_rank' => count($places),
                'badge_text' => $badge,
                'current_crowd_level' => 'moderate',
                'biography' => $bio,
                'image_url' => "https://images.unsplash.com/{$photo}?auto=format&fit=crop&w=1200&q=85",
                'is_published' => true,
            ]);
            DestinationNearby::firstOrCreate(
                ['destination_id' => $destination->id, 'name' => $category === 'temple' ? 'Historic town centre' : 'Scenic viewpoint'],
                ['category' => 'sightseeing', 'distance_km' => 3.5],
            );
        }

        $destination = Destination::where('slug', 'khatushyam-mandir')->firstOrFail();
        User::where('role', 'temple_admin')->update(['parent_entity_id' => $destination->id]);
        TempleEmployee::updateOrCreate([
            'destination_id' => $destination->id,
            'name' => 'Shyam Seva Pujari',
        ], [
            'user_id' => User::where('role', 'temple_admin')->value('id'),
            'role' => 'Pujari',
            'phone' => '+91 90000 10002',
            'monthly_salary' => 18000,
            'is_active' => true,
        ]);
        $hotel = Hotel::updateOrCreate(['slug' => 'shyam-garden-retreat'], [
            'destination_id' => $destination->id,
            'owner_user_id' => User::where('role', 'hotel_owner')->value('id'),
            'name' => 'Shyam Garden Retreat',
            'address' => 'Ringas Road, Khatushyamji, Rajasthan',
            'phone' => '+91 90000 10001',
            'image_url' => 'https://images.unsplash.com/photo-1566073771259-6a8506099945?auto=format&fit=crop&w=1000&q=80',
            'approval_status' => app()->environment('production') ? 'pending' : 'approved',
            'waitlist_enabled' => true,
        ]);
        User::where('role', 'hotel_owner')->update(['parent_entity_id' => $hotel->id]);
        HotelRoom::updateOrCreate(['hotel_id' => $hotel->id, 'name' => 'Courtyard Double'], [
            'capacity' => 2, 'inventory' => 8, 'price_per_night' => 2499, 'is_sold_out' => false,
        ]);

        TempleSlot::updateOrCreate([
            'destination_id' => $destination->id, 'label' => 'Morning VIP Darshan',
            'slot_date' => now()->addDays(7)->toDateString(),
        ], [
            'type' => 'vip_darshan',
            'starts_at' => '06:00:00',
            'ends_at' => '08:00:00',
            'quota' => 80,
            'booked_count' => 0,
            'price' => 500,
            'is_active' => true,
        ]);

        PromoCode::updateOrCreate(['code' => 'SABDONE500'], [
            'description' => 'Welcome offer on eligible bookings',
            'discount_amount' => 500,
            'max_redemptions' => 5000,
            'redemption_count' => 0,
            'minimum_order' => 2000,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addMonths(3),
            'is_active' => true,
        ]);
    }
}
