<?php

namespace Tests\Feature;

use App\Models\ArziRequest;
use App\Models\Booking;
use App\Models\CmsBlock;
use App\Models\Destination;
use App\Models\Hotel;
use App\Models\HotelRoom;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\SeoMeta;
use App\Models\TempleSlot;
use App\Models\User;
use App\Models\Wallet;
use App\Services\BusApiService;
use App\Services\FlightApiService;
use App\Services\IrctcRailService;
use App\Services\QrTokenService;
use App\Services\TravelBookingFulfillmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SabDoneFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_cannot_open_staff_portal(): void
    {
        $customer = User::create(['name' => 'Traveler', 'email' => 'traveler@example.com', 'role' => 'customer']);

        $this->actingAs($customer)->get('/super-admin')->assertForbidden();
    }

    public function test_public_destination_authentication_and_sitemap_views_render(): void
    {
        $this->seed();

        $this->get('/login')->assertOk()->assertSee('Customer OTP');
        $this->get('/signup')->assertOk()->assertSee('Create your account');
        $this->get('/destination/khatushyam-mandir')
            ->assertOk()
            ->assertSee('Khatushyam Mandir')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->get('/sitemap.xml')->assertOk()->assertSee('destination/khatushyam-mandir');
    }

    public function test_published_homepage_content_and_seo_metadata_are_applied(): void
    {
        CmsBlock::create([
            'key' => 'home_hero',
            'title' => 'A CMS headline',
            'content' => 'A CMS intro for the homepage.',
            'is_published' => true,
        ]);
        SeoMeta::create([
            'path' => '/',
            'title' => 'SabDone SEO title',
            'description' => 'Search optimized homepage description.',
            'keywords' => 'travel, darshan',
            'schema_json' => ['@context' => 'https://schema.org', '@type' => 'WebSite'],
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('A CMS headline')
            ->assertSee('A CMS intro for the homepage.')
            ->assertSee('<title>SabDone SEO title</title>', false)
            ->assertSee('Search optimized homepage description.')
            ->assertSee('"@type":"WebSite"', false);
    }

    public function test_hotel_search_uses_approved_in_house_inventory_and_guest_capacity(): void
    {
        $destination = Destination::create(['name' => 'Blue Mountain', 'slug' => 'blue-mountain']);
        $approvedHotel = Hotel::create([
            'destination_id' => $destination->id,
            'name' => 'Alpine Stay',
            'slug' => 'alpine-stay',
            'approval_status' => 'approved',
        ]);
        HotelRoom::create([
            'hotel_id' => $approvedHotel->id,
            'name' => 'Family Room',
            'capacity' => 4,
            'inventory' => 2,
            'price_per_night' => 1250,
            'is_sold_out' => false,
        ]);
        $pendingHotel = Hotel::create([
            'destination_id' => $destination->id,
            'name' => 'Unapproved Inn',
            'slug' => 'unapproved-inn',
            'approval_status' => 'pending',
        ]);
        HotelRoom::create([
            'hotel_id' => $pendingHotel->id,
            'name' => 'Guest Room',
            'capacity' => 4,
            'inventory' => 2,
            'price_per_night' => 1000,
            'is_sold_out' => false,
        ]);
        $approvedHotel->rooms()->create([
            'name' => 'Single Room',
            'capacity' => 1,
            'inventory' => 3,
            'price_per_night' => 700,
            'is_sold_out' => false,
        ]);

        $this->get('/search?type=hotel&query=Blue%20Mountain&guests=3')
            ->assertOk()
            ->assertSee('Alpine Stay')
            ->assertSee('₹1,250.00')
            ->assertDontSee('Unapproved Inn')
            ->assertDontSee('Single Room');
    }

    public function test_hotel_date_overlap_filters_inventory_and_holds_rooms_until_payment(): void
    {
        $customer = User::create(['name' => 'Hotel Traveler', 'email' => 'hotel-traveler@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Date Stay', 'slug' => 'date-stay']);
        $hotel = Hotel::create([
            'destination_id' => $destination->id,
            'name' => 'Date Stay Inn',
            'slug' => 'date-stay-inn',
            'approval_status' => 'approved',
        ]);
        $room = HotelRoom::create([
            'hotel_id' => $hotel->id,
            'name' => 'Double Room',
            'capacity' => 2,
            'inventory' => 2,
            'price_per_night' => 100,
            'is_sold_out' => false,
        ]);
        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(12)->toDateString();
        Wallet::create(['user_id' => $customer->id, 'balance' => 1000]);

        $this->get("/search?type=hotel&query=Date%20Stay&guests=2&check_in={$checkIn}&check_out={$checkOut}")
            ->assertOk()->assertSee('2 rooms available for dates');
        $this->actingAs($customer)->post('/bookings/hotel', [
            'room_id' => $room->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => 2,
            'quantity' => 1,
        ])->assertRedirect(route('account'));
        $firstBooking = Booking::where('type', 'hotel')->firstOrFail();
        $this->assertSame('200.00', $firstBooking->fresh()->total_amount);
        $this->assertDatabaseHas('hotel_room_reservations', [
            'booking_id' => $firstBooking->id,
            'hotel_room_id' => $room->id,
            'status' => 'pending',
        ]);
        $this->assertSame('2', (string) $room->fresh()->total_rooms);
        $this->post('/payments/wallet', ['booking_id' => $firstBooking->id])->assertRedirect(route('account'));
        $this->assertDatabaseHas('hotel_room_reservations', ['booking_id' => $firstBooking->id, 'status' => 'confirmed']);

        $this->get("/search?type=hotel&query=Date%20Stay&guests=2&check_in={$checkIn}&check_out={$checkOut}")
            ->assertOk()->assertSee('1 rooms available for dates');
        $this->post('/bookings/hotel', [
            'room_id' => $room->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => 2,
            'quantity' => 1,
        ])->assertRedirect(route('account'));
        $secondBooking = Booking::where('type', 'hotel')->latest('id')->firstOrFail();
        $this->post('/bookings/hotel', [
            'room_id' => $room->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => 2,
            'quantity' => 1,
        ])->assertSessionHasErrors('reservation');
        $this->assertSame('pending', $secondBooking->fresh()->status);

        $nextCheckIn = now()->addDays(12)->toDateString();
        $nextCheckOut = now()->addDays(14)->toDateString();
        $nextDates = $this->get("/search?type=hotel&query=Date%20Stay&guests=2&check_in={$nextCheckIn}&check_out={$nextCheckOut}")
            ->assertOk()->viewData('results');
        $this->assertSame(2, (int) $nextDates->first()->rooms->first()->total_rooms - (int) $nextDates->first()->rooms->first()->reserved_rooms);
    }

    public function test_amadeus_flight_search_authenticates_and_uses_validated_criteria(): void
    {
        config(['services.travel.flight' => [
            'base_url' => 'https://test.api.amadeus.com',
            'api_key' => 'test-client-id',
            'api_secret' => 'test-client-secret',
        ]]);
        Cache::forget('amadeus.access_token.'.hash('sha256', 'https://test.api.amadeus.com|test-client-id'));
        Http::fake([
            'test.api.amadeus.com/v1/security/oauth2/token' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => 1800,
            ]),
            'test.api.amadeus.com/v2/shopping/flight-offers*' => Http::response([
                'data' => [['id' => 'offer-1']],
            ]),
        ]);
        $criteria = [
            'originLocationCode' => 'JFK',
            'destinationLocationCode' => 'LAX',
            'departureDate' => now()->addDays(3)->toDateString(),
            'adults' => 1,
        ];

        $result = app(FlightApiService::class)->search($criteria);

        $this->assertSame('offer-1', $result['data'][0]['id']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/security/oauth2/token')
            && $request['client_id'] === 'test-client-id');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v2/shopping/flight-offers')
            && $request->hasHeader('Authorization', 'Bearer test-access-token')
            && $request['originLocationCode'] === 'JFK'
            && $request['destinationLocationCode'] === 'LAX');
    }

    public function test_bus_client_uses_https_basic_auth_and_supplier_cities_endpoint(): void
    {
        config(['services.travel.bus' => [
            'base_url' => 'https://bus.supplier.example',
            'consumer_key' => 'consumer-key',
            'consumer_secret' => 'consumer-secret',
        ]]);
        Http::fake(['bus.supplier.example/api/cities.json' => Http::response(['cities' => []])]);

        $result = app(BusApiService::class)->cities();

        $this->assertSame([], $result['cities']);
        Http::assertSent(fn ($request) => $request->url() === 'https://bus.supplier.example/api/cities.json'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('consumer-key:consumer-secret')));
    }

    public function test_rail_psp_uses_oauth_agent_header_and_verifies_raw_webhook_hmac(): void
    {
        config(['services.travel.rail' => [
            'base_url' => 'https://rail.supplier.example',
            'client_id' => 'rail-client',
            'client_secret' => 'rail-secret',
            'agent_id' => 'agent-42',
            'webhook_secret' => 'rail-webhook-secret',
        ]]);
        Cache::forget('rail.access_token.'.hash('sha256', 'https://rail.supplier.example|rail-client'));
        Http::fake(function (ClientRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/oauth/token') {
                return Http::response(['access_token' => 'rail-access-token', 'expires_in' => 1800]);
            }
            if ($path === '/v1/trains/search') {
                return Http::response(['trains' => [['trainNumber' => '12345', 'trainName' => 'Sample Express']]]);
            }

            return Http::response(['message' => 'Unexpected rail request'], 404);
        });

        $result = app(IrctcRailService::class)->search([
            'source' => 'NDLS',
            'destination' => 'JP',
            'journeyDate' => now()->addDays(3)->toDateString(),
            'quota' => 'GENERAL',
        ]);
        $this->assertSame('12345', $result['trains'][0]['trainNumber']);
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/trains/search')
            && $request->hasHeader('Authorization', 'Bearer rail-access-token')
            && $request->hasHeader('X-Agent-ID', 'agent-42'));

        $payload = json_encode(['event' => 'booking.updated', 'pnr' => '1234567890'], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $payload, 'rail-webhook-secret');
        $this->assertSame(['event' => 'booking.updated', 'pnr' => '1234567890'], app(IrctcRailService::class)->verifyWebhook($payload, $signature));
        $this->expectException(\RuntimeException::class);
        app(IrctcRailService::class)->verifyWebhook($payload, 'bad-signature');
    }

    public function test_flight_customer_flow_searches_prices_pays_fulfills_and_downloads_ticket(): void
    {
        config(['services.travel.flight' => [
            'base_url' => 'https://test.api.amadeus.com',
            'api_key' => 'flight-client',
            'api_secret' => 'flight-secret',
            'agency_code' => 'agency-1',
            'environment' => 'sandbox',
        ]]);
        Cache::flush();
        $customer = User::create(['name' => 'Flight Traveler', 'email' => 'flight@example.com', 'role' => 'customer']);
        Wallet::create(['user_id' => $customer->id, 'balance' => 500]);
        $offer = [
            'type' => 'flight-offer',
            'id' => 'offer-1',
            'price' => ['currency' => 'INR', 'total' => '125.00'],
            'itineraries' => [[
                'segments' => [[
                    'carrierCode' => 'SD',
                    'number' => '101',
                    'departure' => ['iataCode' => 'DEL', 'at' => now()->addDays(3)->toIso8601String()],
                    'arrival' => ['iataCode' => 'JAI', 'at' => now()->addDays(3)->addHour()->toIso8601String()],
                ]],
            ]],
        ];
        Http::fake(function (ClientRequest $request) use ($offer) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v1/security/oauth2/token') {
                return Http::response(['access_token' => 'flight-token', 'expires_in' => 1800]);
            }
            if ($path === '/v2/shopping/flight-offers') {
                return Http::response(['data' => [$offer]]);
            }
            if ($path === '/v1/shopping/flight-offers/pricing') {
                return Http::response(['data' => ['flightOffers' => [$offer]]]);
            }
            if ($path === '/v1/booking/flight-orders') {
                return Http::response(['data' => [
                    'id' => 'flight-order-1',
                    'associatedRecords' => [['reference' => 'FLTPNR123']],
                ]]);
            }

            return Http::response(['message' => 'Unexpected flight request'], 404);
        });

        $this->get('/search?type=flight&originLocationCode=DEL&destinationLocationCode=JAI&departureDate='.now()->addDays(3)->toDateString())
            ->assertOk()->assertSee('DEL')->assertSee('₹125.00');
        $this->actingAs($customer)->post('/bookings/travel', [
            'provider' => 'flight',
            'offer_json' => json_encode($offer, JSON_THROW_ON_ERROR),
            'first_name' => 'Asha',
            'last_name' => 'Sharma',
            'date_of_birth' => '1990-01-01',
            'gender' => 'FEMALE',
            'country_calling_code' => '91',
            'phone' => '9876543210',
            'email' => 'flight@example.com',
        ])->assertRedirect(route('account'));
        $booking = Booking::where('type', 'flight')->firstOrFail();
        $this->actingAs($customer)->post('/payments/wallet', ['booking_id' => $booking->id])
            ->assertRedirect(route('account'));

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('FLTPNR123', $booking->fresh()->pnr);
        $this->get(route('bookings.ticket', $booking))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertSee('%PDF-1.4')
            ->assertSee('FLTPNR123')
            ->assertSee('ASHA SHARMA');
    }

    public function test_rail_customer_flow_locks_fare_books_pnr_and_downloads_ticket(): void
    {
        config(['services.travel.rail' => [
            'base_url' => 'https://rail.supplier.example',
            'client_id' => 'rail-client',
            'client_secret' => 'rail-secret',
            'agent_id' => 'agent-42',
            'webhook_secret' => 'rail-webhook-secret',
        ]]);
        Cache::flush();
        $customer = User::create(['name' => 'Rail Traveler', 'email' => 'rail@example.com', 'role' => 'customer']);
        Wallet::create(['user_id' => $customer->id, 'balance' => 500]);
        Http::fake(function (ClientRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/oauth/token') {
                return Http::response(['access_token' => 'rail-token', 'expires_in' => 1800]);
            }
            if ($path === '/v1/trains/search') {
                return Http::response(['trains' => [[
                    'trainNumber' => '12345',
                    'trainName' => 'Mountain Express',
                    'classes' => [['classCode' => '3A', 'fare' => '250.00', 'availability' => 'AVAILABLE']],
                ]]]);
            }
            if ($path === '/v1/trains/availability') {
                return Http::response(['status' => 'AVAILABLE', 'fareLockToken' => 'lock-1', 'totalFare' => '250.00']);
            }
            if ($path === '/v1/bookings/create') {
                return Http::response([
                    'status' => 'BOOKED',
                    'pnr' => 'RAILPNR123',
                    'ticketNumber' => 'TICKET123',
                    'totalCharged' => '250.00',
                ]);
            }

            return Http::response(['message' => 'Unexpected rail request'], 404);
        });
        $journeyDate = now()->addDays(4)->toDateString();

        $this->get("/search?type=train&source=NDLS&destination=JP&journeyDate={$journeyDate}&quota=GN")
            ->assertOk()->assertSee('Mountain Express');
        $this->actingAs($customer)->post('/bookings/travel', [
            'provider' => 'rail',
            'train_number' => '12345',
            'train_name' => 'Mountain Express',
            'source' => 'NDLS',
            'destination' => 'JP',
            'journey_date' => $journeyDate,
            'quota' => 'GN',
            'class_code' => '3A',
            'boarding_station' => 'NDLS',
            'mobile' => '9876543210',
            'email' => 'rail@example.com',
            'passengers' => [['name' => 'Ravi Singh', 'age' => 32, 'gender' => 'M']],
        ])->assertRedirect(route('account'));
        $booking = Booking::where('type', 'rail')->firstOrFail();
        $this->actingAs($customer)->post('/payments/wallet', ['booking_id' => $booking->id])
            ->assertRedirect(route('account'));

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('RAILPNR123', $booking->fresh()->pnr);
        $this->get(route('bookings.ticket', $booking))
            ->assertOk()->assertSee('RAILPNR123')->assertSee('Ravi Singh');
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/bookings/create')
            && $request->hasHeader('X-Agent-ID', 'agent-42')
            && $request->hasHeader('Authorization', 'Bearer rail-token'));
    }

    public function test_bus_customer_flow_holds_seat_confirms_booking_and_downloads_ticket(): void
    {
        config(['services.travel.bus' => [
            'base_url' => 'https://bus.supplier.example',
            'username' => 'bus-user',
            'password' => 'bus-password',
        ]]);
        $customer = User::create(['name' => 'Bus Traveler', 'email' => 'bus@example.com', 'role' => 'customer']);
        Wallet::create(['user_id' => $customer->id, 'balance' => 500]);
        Http::fake(function (ClientRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/schedule/SCHED1.json') {
                return Http::response(['result' => ['seat_layout' => [[
                    'seat_no' => 'A1',
                    'is_available' => true,
                    'fare' => '75.00',
                    'total_fare' => '75.00',
                ]]]]);
            }
            if ($path === '/api/tentative_booking/SCHED1.json') {
                return Http::response(['result' => ['ticket_details' => [
                    'pnr_number' => 'BUSPNR123',
                    'total_fare' => '75.00',
                    'hold_expires_in_seconds' => 900,
                ]]]);
            }
            if ($path === '/api/confirm_booking/BUSPNR123.json') {
                return Http::response(['result' => ['ticket_details' => [
                    'status' => 'Confirmed',
                    'total_fare' => '75.00',
                ]]]);
            }

            return Http::response(['message' => 'Unexpected bus request'], 404);
        });
        $travelDate = now()->addDays(5)->toDateString();

        $this->get("/search?type=bus&origin_id=1&destination_id=2&travel_date={$travelDate}&schedule_id=SCHED1")
            ->assertOk()->assertSee('A1');
        $this->actingAs($customer)->post('/bookings/travel', [
            'provider' => 'bus',
            'schedule_id' => 'SCHED1',
            'operator_name' => 'Highland Coaches',
            'travel_date' => $travelDate,
            'seat_no' => 'A1',
            'title' => 'Ms',
            'passenger_name' => 'Meera Patel',
            'age' => 29,
            'mobile' => '9876543210',
            'email' => 'bus@example.com',
            'boarding_stage' => 1,
            'drop_stage' => 2,
        ])->assertRedirect(route('account'));
        $booking = Booking::where('type', 'bus')->firstOrFail();
        $this->actingAs($customer)->post('/payments/wallet', ['booking_id' => $booking->id])
            ->assertRedirect(route('account'));

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('BUSPNR123', $booking->fresh()->pnr);
        $this->get(route('bookings.ticket', $booking))
            ->assertOk()->assertSee('BUSPNR123')->assertSee('Meera Patel');
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/api/confirm_booking/BUSPNR123.json')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('bus-user:bus-password')));
    }

    public function test_paid_travel_booking_remains_pending_when_supplier_credentials_are_missing(): void
    {
        config(['services.travel.flight' => [
            'base_url' => null,
            'api_key' => null,
            'api_secret' => null,
        ]]);
        $customer = User::create(['name' => 'Pending Traveler', 'email' => 'pending-flight@example.com', 'role' => 'customer']);
        $booking = Booking::create([
            'reference' => 'SDPNRPENDING1',
            'user_id' => $customer->id,
            'type' => 'flight',
            'status' => 'pnr_pending',
            'title' => 'DEL → JAI',
            'details' => ['provider' => 'flight'],
            'total_amount' => 100,
        ]);
        $booking->paymentTransactions()->create([
            'user_id' => $customer->id,
            'provider' => 'razorpay',
            'merchant_reference' => 'SDPNRPENDINGPAY',
            'provider_order_id' => 'order_pending_travel',
            'provider_payment_id' => 'pay_pending_travel',
            'amount_minor' => 10000,
            'currency' => 'INR',
            'status' => 'captured',
        ]);

        $this->assertSame('pnr_pending', app(TravelBookingFulfillmentService::class)->fulfill($booking->id));
        $this->assertSame('pnr_pending', $booking->fresh()->status);
        $this->assertSame('waiting_for_credentials', $booking->fresh()->details['fulfillment_status']);
        $this->assertDatabaseMissing('qr_passes', ['booking_id' => $booking->id]);
    }

    public function test_phonepe_v2_iframe_checkout_verifies_status_and_deduplicates_signed_webhooks(): void
    {
        config(['services.payments.phonepe' => [
            'client_id' => 'phonepe-client',
            'client_secret' => 'phonepe-secret',
            'client_version' => '1',
            'environment' => 'sandbox',
            'webhook_username' => 'phonepe-user',
            'webhook_password' => 'phonepe-pass',
        ]]);
        PaymentGateway::create(['provider' => 'phonepe', 'is_active' => false, 'is_configured' => false]);
        $cmsEditor = User::create(['name' => 'CMS Editor', 'email' => 'phonepe-cms@example.com', 'role' => 'cms']);
        $this->actingAs($cmsEditor)->post('/cms-panel/gateway', ['provider' => 'phonepe'])->assertRedirect();
        $this->assertDatabaseHas('payment_gateways', ['provider' => 'phonepe', 'is_active' => true, 'is_configured' => true]);
        $customer = User::create(['name' => 'PhonePe Traveler', 'email' => 'phonepe@example.com', 'role' => 'customer']);
        $booking = Booking::create([
            'reference' => 'SDPHONEPE01',
            'user_id' => $customer->id,
            'type' => 'package',
            'status' => 'pending',
            'title' => 'PhonePe test journey',
            'total_amount' => 42.50,
        ]);
        $phonepeRefundOrderReference = null;
        Http::fake(function (ClientRequest $request) use (&$phonepeRefundOrderReference) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/v1/oauth/token')) {
                return Http::response(['access_token' => 'phonepe-access-token', 'expires_in' => 1800]);
            }
            if (str_ends_with($path, '/checkout/v2/pay')) {
                return Http::response([
                    'orderId' => 'phonepe-order-1',
                    'redirectUrl' => 'https://mercury.phonepe.com/pay/test-order',
                ]);
            }
            if (preg_match('#/checkout/v2/order/(SD[A-Z0-9]+)/status$#', $path, $matches)) {
                return Http::response([
                    'merchantOrderId' => $matches[1],
                    'orderId' => 'phonepe-order-1',
                    'amount' => 4250,
                    'state' => 'COMPLETED',
                    'paymentDetails' => [[
                        'transactionId' => 'phonepe-payment-1',
                        'paymentMode' => 'UPI',
                    ]],
                ]);
            }
            if (str_ends_with($path, '/payments/v2/refund')) {
                $phonepeRefundOrderReference = $request['originalMerchantOrderId'];

                return Http::response([
                    'refundId' => 'phonepe-refund-1',
                    'originalMerchantOrderId' => $phonepeRefundOrderReference,
                    'amount' => 4250,
                    'state' => 'COMPLETED',
                ]);
            }
            if (preg_match('#/payments/v2/refund/(SD[A-Z0-9]+R)/status$#', $path, $matches)) {
                return Http::response([
                    'refundId' => 'phonepe-refund-1',
                    'merchantRefundId' => $matches[1],
                    'originalMerchantOrderId' => $phonepeRefundOrderReference,
                    'amount' => 4250,
                    'state' => 'COMPLETED',
                ]);
            }

            return Http::response(['message' => 'Unexpected PhonePe request'], 404);
        });

        $orderResponse = $this->actingAs($customer)->postJson('/payments/phonepe/orders', ['booking_id' => $booking->id])
            ->assertOk()
            ->assertJsonPath('redirect_url', 'https://mercury.phonepe.com/pay/test-order');
        $transactionId = $orderResponse->json('transaction_id');
        $merchantOrderId = $orderResponse->json('merchant_order_id');
        $this->get('/account')->assertOk()->assertSee('Pay with PhonePe')->assertSee('PhonePeCheckout.transact');
        Wallet::updateOrCreate(['user_id' => $customer->id], ['balance' => 100]);
        $this->post('/payments/wallet', ['booking_id' => $booking->id])->assertConflict();
        $this->assertSame('100.00', Wallet::where('user_id', $customer->id)->value('balance'));

        $this->postJson('/payments/phonepe/verify', ['transaction_id' => $transactionId])
            ->assertOk()
            ->assertJsonPath('status', 'captured');
        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('phonepe-payment-1', PaymentTransaction::findOrFail($transactionId)->provider_payment_id);
        $this->assertDatabaseHas('qr_passes', ['booking_id' => $booking->id]);
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/checkout/v2/pay')
            && $request->hasHeader('Authorization', 'O-Bearer phonepe-access-token')
            && $request['merchantOrderId'] === $merchantOrderId
            && $request['amount'] === 4250);

        $payload = json_encode([
            'eventId' => 'phonepe-event-1',
            'event' => 'checkout.order.completed',
            'merchantOrderId' => $merchantOrderId,
        ], JSON_THROW_ON_ERROR);
        $signature = 'SHA256 '.hash('sha256', 'phonepe-user:phonepe-pass');
        $this->call('POST', '/api/webhooks/phonepe', [], [], [], [
            'HTTP_AUTHORIZATION' => $signature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload)->assertOk()->assertJsonPath('duplicate', false);
        $this->call('POST', '/api/webhooks/phonepe', [], [], [], [
            'HTTP_AUTHORIZATION' => $signature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('payment_webhook_events', 1);

        $admin = User::create(['name' => 'PhonePe Admin', 'email' => 'phonepe-admin@example.com', 'role' => 'admin']);
        $this->actingAs($admin)->postJson("/admin/payments/{$transactionId}/refund")
            ->assertOk()
            ->assertJsonPath('refund_id', 'phonepe-refund-1')
            ->assertJsonPath('status', 'COMPLETED');
        $this->assertSame('refunded', PaymentTransaction::findOrFail($transactionId)->status);
        $this->assertSame('refunded', $booking->fresh()->status);
        $refundPayload = json_encode([
            'eventId' => 'phonepe-refund-event-1',
            'event' => 'refund.completed',
            'merchantRefundId' => $merchantOrderId.'R',
            'originalMerchantOrderId' => $merchantOrderId,
        ], JSON_THROW_ON_ERROR);
        $refundSignature = hash('sha256', 'phonepe-user:phonepe-pass');
        $this->call('POST', '/api/webhooks/phonepe', [], [], [], [
            'HTTP_AUTHORIZATION' => $refundSignature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $refundPayload)->assertOk()->assertJsonPath('duplicate', false);
        $this->assertDatabaseCount('payment_webhook_events', 2);
    }

    public function test_cashfree_seamless_checkout_verifies_signed_webhooks_and_reconciles_refund_once(): void
    {
        config(['services.payments.cashfree' => [
            'app_id' => 'cashfree-app',
            'secret_key' => 'cashfree-secret',
            'api_version' => '2023-08-01',
            'environment' => 'sandbox',
            'webhook_secret' => 'cashfree-webhook-secret',
            'customer_phone_country_code' => '91',
        ]]);
        PaymentGateway::create(['provider' => 'cashfree', 'is_active' => false, 'is_configured' => false]);
        $cmsEditor = User::create(['name' => 'Cashfree CMS', 'email' => 'cashfree-cms@example.com', 'role' => 'cms']);
        $this->actingAs($cmsEditor)->post('/cms-panel/gateway', ['provider' => 'cashfree'])->assertRedirect();
        $customer = User::create([
            'name' => 'Cashfree Traveler',
            'email' => 'cashfree@example.com',
            'phone' => '+919876543210',
            'role' => 'customer',
        ]);
        $booking = Booking::create([
            'reference' => 'SDCASHFREE01',
            'user_id' => $customer->id,
            'type' => 'package',
            'status' => 'pending',
            'title' => 'Cashfree test journey',
            'total_amount' => 42.50,
        ]);
        Http::fake(function (ClientRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/pg/orders') {
                return Http::response([
                    'order_id' => $request['order_id'],
                    'payment_session_id' => 'cashfree-session-1',
                ]);
            }
            if (preg_match('#/pg/orders/(SD[A-Z0-9]+)$#', $path, $matches)) {
                return Http::response([
                    'order_id' => $matches[1],
                    'order_amount' => 42.50,
                    'order_currency' => 'INR',
                    'order_status' => 'PAID',
                ]);
            }
            if (preg_match('#/pg/orders/(SD[A-Z0-9]+)/payments$#', $path)) {
                return Http::response([[
                    'cf_payment_id' => 'cf-payment-1',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ]]);
            }
            if (preg_match('#/pg/orders/(SD[A-Z0-9]+)/refunds$#', $path)) {
                return Http::response([
                    'cf_refund_id' => 'cf-refund-1',
                    'refund_amount' => 42.50,
                    'refund_status' => 'SUCCESS',
                ]);
            }
            if (preg_match('#/pg/orders/(SD[A-Z0-9]+)/refunds/cf-refund-1$#', $path)) {
                return Http::response([
                    'cf_refund_id' => 'cf-refund-1',
                    'refund_amount' => 42.50,
                    'refund_status' => 'SUCCESS',
                ]);
            }

            return Http::response(['message' => 'Unexpected Cashfree request'], 404);
        });

        $orderResponse = $this->actingAs($customer)->postJson('/payments/cashfree/orders', ['booking_id' => $booking->id])
            ->assertOk()
            ->assertJsonPath('payment_session_id', 'cashfree-session-1')
            ->assertJsonPath('environment', 'sandbox');
        $transactionId = $orderResponse->json('transaction_id');
        $transaction = PaymentTransaction::findOrFail($transactionId);
        $this->get('/account')->assertOk()->assertSee('Pay with Cashfree')->assertSee('sdk.cashfree.com/js/v3/cashfree.js');

        $this->postJson('/payments/cashfree/verify', ['transaction_id' => $transactionId])
            ->assertOk()->assertJsonPath('status', 'captured');
        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('cf-payment-1', $transaction->fresh()->provider_payment_id);

        $timestamp = (string) now()->timestamp;
        $payload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'data' => [
                'order' => ['order_id' => $transaction->provider_order_id],
                'payment' => ['cf_payment_id' => 'cf-payment-1', 'payment_status' => 'SUCCESS'],
            ],
        ], JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $timestamp.$payload, 'cashfree-webhook-secret', true));
        $callWebhook = fn () => $this->call('POST', '/api/webhooks/cashfree', [], [], [], [
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload);
        $callWebhook()->assertOk()->assertJsonPath('duplicate', false);
        $callWebhook()->assertOk()->assertJsonPath('duplicate', true);

        $admin = User::create(['name' => 'Cashfree Admin', 'email' => 'cashfree-admin@example.com', 'role' => 'admin']);
        $this->actingAs($admin)->postJson("/admin/payments/{$transactionId}/refund")
            ->assertOk()->assertJsonPath('refund_id', 'cf-refund-1')->assertJsonPath('status', 'SUCCESS');
        $this->assertSame('refunded', $transaction->fresh()->status);
        $this->assertSame('refunded', $booking->fresh()->status);
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => Wallet::where('user_id', $customer->id)->value('id'),
            'type' => 'refund',
            'reference' => 'provider-refund:'.$transaction->merchant_reference.':cf-refund-1',
            'status' => 'completed',
        ]);
        $this->assertSame('0.00', Wallet::where('user_id', $customer->id)->value('balance'));

        $refundPayload = json_encode([
            'type' => 'REFUND_STATUS_WEBHOOK',
            'data' => [
                'order' => ['order_id' => $transaction->provider_order_id],
                'refund' => ['cf_refund_id' => 'cf-refund-1'],
            ],
        ], JSON_THROW_ON_ERROR);
        $refundSignature = base64_encode(hash_hmac('sha256', $timestamp.$refundPayload, 'cashfree-webhook-secret', true));
        $this->call('POST', '/api/webhooks/cashfree', [], [], [], [
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => $refundSignature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $refundPayload)->assertOk()->assertJsonPath('duplicate', false);
        $this->assertSame(4250, $transaction->fresh()->refunded_amount_minor);
        $replayedRefundPayload = json_encode([
            'type' => 'REFUND_STATUS_WEBHOOK',
            'event_time' => now()->addSecond()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => $transaction->provider_order_id],
                'refund' => ['cf_refund_id' => 'cf-refund-1'],
            ],
        ], JSON_THROW_ON_ERROR);
        $replayedRefundSignature = base64_encode(hash_hmac(
            'sha256',
            $timestamp.$replayedRefundPayload,
            'cashfree-webhook-secret',
            true,
        ));
        $this->call('POST', '/api/webhooks/cashfree', [], [], [], [
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => $replayedRefundSignature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $replayedRefundPayload)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(4250, $transaction->fresh()->refunded_amount_minor);
        $this->assertSame('0.00', Wallet::where('user_id', $customer->id)->value('balance'));
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_razorpay_checkout_creates_server_order_and_confirms_only_verified_capture(): void
    {
        config(['services.payments.cashback_percent' => 5]);
        config(['services.payments.razorpay' => [
            'key_id' => 'rzp_test_id',
            'key_secret' => 'test-secret',
            'webhook_secret' => 'webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1',
        ]]);
        PaymentGateway::create(['provider' => 'razorpay', 'is_active' => true, 'is_configured' => true]);
        $customer = User::create(['name' => 'Traveler', 'email' => 'pay@example.com', 'role' => 'customer']);
        $booking = Booking::create([
            'reference' => 'SDPAYMENT01',
            'user_id' => $customer->id,
            'type' => 'package',
            'status' => 'pending',
            'title' => 'Test journey',
            'total_amount' => 123.45,
        ]);
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_test_1', 'status' => 'created']),
            'api.razorpay.com/v1/payments/pay_test_1' => Http::response([
                'id' => 'pay_test_1',
                'order_id' => 'order_test_1',
                'amount' => 12345,
                'currency' => 'INR',
                'status' => 'captured',
                'captured' => true,
                'method' => 'upi',
            ]),
        ]);

        $this->actingAs($customer)->postJson('/payments/razorpay/orders', ['booking_id' => $booking->id])
            ->assertOk()
            ->assertJsonPath('order_id', 'order_test_1')
            ->assertJsonPath('amount', 12345)
            ->assertJsonPath('key', 'rzp_test_id');

        $this->postJson('/payments/razorpay/verify', [
            'razorpay_order_id' => 'order_test_1',
            'razorpay_payment_id' => 'pay_test_1',
            'razorpay_signature' => str_repeat('0', 64),
        ])->assertUnprocessable();
        $this->assertSame('pending', $booking->fresh()->status);

        $signature = hash_hmac('sha256', 'order_test_1|pay_test_1', 'test-secret');
        $this->postJson('/payments/razorpay/verify', [
            'razorpay_order_id' => 'order_test_1',
            'razorpay_payment_id' => 'pay_test_1',
            'razorpay_signature' => $signature,
        ])->assertOk()->assertJsonPath('status', 'captured');

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('captured', PaymentTransaction::firstOrFail()->status);
        $this->assertSame('6.17', Wallet::where('user_id', $customer->id)->value('cashback_balance'));
        $pass = $booking->qrPass()->firstOrFail();
        $this->assertSame(hash('sha256', Crypt::decryptString($pass->token_encrypted)), $pass->token_hash);
    }

    public function test_wallet_checkout_debits_atomically_and_confirms_darshan_capacity(): void
    {
        $customer = User::create(['name' => 'Wallet Traveler', 'email' => 'wallet@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Wallet Shrine', 'slug' => 'wallet-shrine']);
        $slot = TempleSlot::create([
            'destination_id' => $destination->id,
            'type' => 'vip_darshan',
            'label' => 'Wallet morning slot',
            'slot_date' => now()->addDays(2)->toDateString(),
            'starts_at' => '06:00:00',
            'ends_at' => '08:00:00',
            'quota' => 1,
            'price' => 200,
        ]);
        $booking = Booking::create([
            'reference' => 'SDWALLETPAY01',
            'user_id' => $customer->id,
            'destination_id' => $destination->id,
            'type' => 'vip_darshan',
            'status' => 'pending',
            'title' => 'Wallet morning slot',
            'details' => ['slot_id' => $slot->id],
            'total_amount' => 200,
        ]);
        Wallet::create(['user_id' => $customer->id, 'balance' => 250]);

        $this->actingAs($customer)->post('/payments/wallet', ['booking_id' => $booking->id])
            ->assertRedirect(route('account'));
        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertDatabaseHas('temple_slots', ['id' => $slot->id, 'booked_count' => 1]);
        $this->assertSame('50.00', Wallet::where('user_id', $customer->id)->value('balance'));
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => Wallet::where('user_id', $customer->id)->value('id'),
            'type' => 'debit',
            'reference' => 'booking:SDWALLETPAY01',
        ]);

        $this->post('/payments/wallet', ['booking_id' => $booking->id])->assertUnprocessable();
        $this->assertSame('50.00', Wallet::where('user_id', $customer->id)->value('balance'));
    }

    public function test_razorpay_webhook_verifies_raw_signature_and_deduplicates_event_ids(): void
    {
        config(['services.payments.razorpay' => [
            'key_id' => 'rzp_test_id',
            'key_secret' => 'test-secret',
            'webhook_secret' => 'webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1',
        ]]);
        $customer = User::create(['name' => 'Traveler', 'email' => 'hook@example.com', 'role' => 'customer']);
        $booking = Booking::create([
            'reference' => 'SDHOOK0001',
            'user_id' => $customer->id,
            'type' => 'package',
            'status' => 'pending',
            'title' => 'Webhook journey',
            'total_amount' => 50,
        ]);
        $transaction = $booking->paymentTransactions()->create([
            'user_id' => $customer->id,
            'provider' => 'razorpay',
            'merchant_reference' => 'SDHOOKMERCHANT01',
            'provider_order_id' => 'order_hook_1',
            'amount_minor' => 5000,
            'currency' => 'INR',
            'status' => 'created',
        ]);
        $payload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_hook_1',
                'order_id' => 'order_hook_1',
                'amount' => 5000,
                'currency' => 'INR',
                'status' => 'captured',
                'captured' => true,
            ]]],
        ], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $payload, 'webhook-secret');
        $headers = [
            'HTTP_X_RAZORPAY_SIGNATURE' => $signature,
            'HTTP_X_RAZORPAY_EVENT_ID' => 'event_test_1',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        $this->call('POST', '/api/webhooks/razorpay', [], [], [], $headers, $payload)
            ->assertOk()->assertJsonPath('duplicate', false);
        $this->call('POST', '/api/webhooks/razorpay', [], [], [], $headers, $payload)
            ->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame('captured', $transaction->fresh()->status);
        $this->assertDatabaseCount('payment_webhook_events', 1);
    }

    public function test_captured_payment_after_darshan_capacity_is_full_is_flagged_for_refund(): void
    {
        config(['services.payments.razorpay' => [
            'key_id' => 'rzp_test_id',
            'key_secret' => 'test-secret',
            'webhook_secret' => 'webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1',
        ]]);
        PaymentGateway::create(['provider' => 'razorpay', 'is_active' => true, 'is_configured' => true]);
        $customer = User::create(['name' => 'Traveler', 'email' => 'capacity@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Full Shrine', 'slug' => 'full-shrine']);
        $slot = TempleSlot::create([
            'destination_id' => $destination->id,
            'type' => 'vip_darshan',
            'label' => 'Full morning slot',
            'slot_date' => now()->addDays(2)->toDateString(),
            'starts_at' => '06:00:00',
            'ends_at' => '08:00:00',
            'quota' => 1,
            'booked_count' => 1,
            'price' => 100,
        ]);
        $booking = Booking::create([
            'reference' => 'SDCAPACITY01',
            'user_id' => $customer->id,
            'destination_id' => $destination->id,
            'type' => 'vip_darshan',
            'status' => 'pending',
            'title' => 'Full morning slot',
            'details' => ['slot_id' => $slot->id],
            'total_amount' => 100,
        ]);
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_capacity_1']),
            'api.razorpay.com/v1/payments/pay_capacity_1' => Http::response([
                'id' => 'pay_capacity_1',
                'order_id' => 'order_capacity_1',
                'amount' => 10000,
                'currency' => 'INR',
                'status' => 'captured',
                'captured' => true,
                'method' => 'upi',
            ]),
            'api.razorpay.com/v1/payments/pay_capacity_1/refund' => Http::response([
                'id' => 'rfnd_capacity_1',
                'status' => 'processed',
                'amount' => 10000,
            ]),
        ]);

        $this->actingAs($customer)->postJson('/payments/razorpay/orders', ['booking_id' => $booking->id])
            ->assertOk();
        $signature = hash_hmac('sha256', 'order_capacity_1|pay_capacity_1', 'test-secret');
        $this->postJson('/payments/razorpay/verify', [
            'razorpay_order_id' => 'order_capacity_1',
            'razorpay_payment_id' => 'pay_capacity_1',
            'razorpay_signature' => $signature,
        ])->assertOk()->assertJsonPath('status', 'refund_required');

        $transaction = $booking->paymentTransactions()->firstOrFail();
        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertSame('refund_required', $transaction->status);
        $this->assertDatabaseHas('temple_slots', ['id' => $slot->id, 'booked_count' => 1]);
        $this->assertDatabaseMissing('qr_passes', ['booking_id' => $booking->id]);
        $this->assertDatabaseMissing('wallets', ['user_id' => $customer->id]);
        $this->actingAs($customer)->get('/account')
            ->assertOk()
            ->assertSee('A refund review is required')
            ->assertDontSee('Pay securely');

        $admin = User::create(['name' => 'Admin', 'email' => 'capacity-admin@example.com', 'role' => 'admin']);
        $this->actingAs($admin)->postJson("/admin/payments/{$transaction->id}/refund")
            ->assertOk()
            ->assertJsonPath('status', 'processed');
        $this->assertSame('refunded', $transaction->fresh()->status);
        $this->assertSame('refunded', $booking->fresh()->status);
    }

    public function test_captured_razorpay_hotel_payment_is_not_confirmed_if_room_capacity_was_lost(): void
    {
        config(['services.payments.razorpay' => [
            'key_id' => 'rzp_test_id',
            'key_secret' => 'test-secret',
            'webhook_secret' => 'webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1',
        ]]);
        PaymentGateway::create(['provider' => 'razorpay', 'is_active' => true, 'is_configured' => true]);
        $customer = User::create(['name' => 'Hotel Traveler', 'email' => 'hotel-capacity@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Capacity Stay', 'slug' => 'capacity-stay']);
        $hotel = Hotel::create([
            'destination_id' => $destination->id,
            'name' => 'Capacity Stay Inn',
            'slug' => 'capacity-stay-inn',
            'approval_status' => 'approved',
        ]);
        $room = HotelRoom::create([
            'hotel_id' => $hotel->id,
            'name' => 'Double Room',
            'capacity' => 2,
            'inventory' => 1,
            'price_per_night' => 100,
        ]);
        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(12)->toDateString();
        $this->actingAs($customer)->post('/bookings/hotel', [
            'room_id' => $room->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => 2,
            'quantity' => 1,
        ])->assertRedirect(route('account'));
        $booking = Booking::where('type', 'hotel')->firstOrFail();
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_hotel_capacity_1']),
            'api.razorpay.com/v1/payments/pay_hotel_capacity_1' => Http::response([
                'id' => 'pay_hotel_capacity_1',
                'order_id' => 'order_hotel_capacity_1',
                'amount' => 20000,
                'currency' => 'INR',
                'status' => 'captured',
                'captured' => true,
                'method' => 'upi',
            ]),
        ]);
        $this->postJson('/payments/razorpay/orders', ['booking_id' => $booking->id])->assertOk();
        $room->update(['total_rooms' => 0]);

        $signature = hash_hmac('sha256', 'order_hotel_capacity_1|pay_hotel_capacity_1', 'test-secret');
        $this->postJson('/payments/razorpay/verify', [
            'razorpay_order_id' => 'order_hotel_capacity_1',
            'razorpay_payment_id' => 'pay_hotel_capacity_1',
            'razorpay_signature' => $signature,
        ])->assertOk()->assertJsonPath('status', 'refund_required');

        $transaction = $booking->paymentTransactions()->firstOrFail();
        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertSame('refund_required', $transaction->status);
        $this->assertDatabaseHas('hotel_room_reservations', [
            'booking_id' => $booking->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('qr_passes', ['booking_id' => $booking->id]);
    }

    public function test_customer_cancellation_credits_wallet_once_and_releases_hotel_room(): void
    {
        $customer = User::create(['name' => 'Refund Traveler', 'email' => 'wallet-refund@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Refund Stay', 'slug' => 'refund-stay']);
        $hotel = Hotel::create([
            'destination_id' => $destination->id,
            'name' => 'Refund Stay Inn',
            'slug' => 'refund-stay-inn',
            'approval_status' => 'approved',
        ]);
        $room = HotelRoom::create([
            'hotel_id' => $hotel->id,
            'name' => 'Double Room',
            'capacity' => 2,
            'inventory' => 1,
            'price_per_night' => 100,
        ]);
        $booking = Booking::create([
            'reference' => 'SDWALLETREFUND',
            'user_id' => $customer->id,
            'destination_id' => $destination->id,
            'type' => 'hotel',
            'status' => 'confirmed',
            'title' => 'Refund Stay Inn · Double Room',
            'details' => ['hotel_id' => $hotel->id, 'room_id' => $room->id],
            'total_amount' => 200,
            'travel_at' => now()->addDays(10),
        ]);
        $booking->hotelReservation()->create([
            'hotel_room_id' => $room->id,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'guests' => 2,
            'quantity' => 1,
            'status' => 'confirmed',
        ]);
        $booking->paymentTransactions()->create([
            'user_id' => $customer->id,
            'provider' => 'razorpay',
            'merchant_reference' => 'SDWALLETREFUNDPAY',
            'provider_order_id' => 'order_wallet_refund',
            'provider_payment_id' => 'pay_wallet_refund',
            'amount_minor' => 20000,
            'currency' => 'INR',
            'status' => 'captured',
        ]);
        Wallet::create(['user_id' => $customer->id, 'balance' => 0]);

        $this->actingAs($customer)->post('/bookings/'.$booking->id.'/cancel', ['refund_to' => 'wallet'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Booking cancelled and the refund was completed.');
        $this->assertSame('refunded', $booking->fresh()->status);
        $this->assertSame('200.00', Wallet::where('user_id', $customer->id)->value('balance'));
        $this->assertDatabaseHas('hotel_room_reservations', ['booking_id' => $booking->id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('wallet_transactions', 1);

        $this->actingAs($customer)->post('/bookings/'.$booking->id.'/cancel', ['refund_to' => 'wallet'])
            ->assertRedirect();
        $this->assertSame('200.00', Wallet::where('user_id', $customer->id)->value('balance'));
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_customer_cancellation_initiates_refund_with_original_provider(): void
    {
        config(['services.payments.razorpay' => [
            'key_id' => 'rzp_test_id',
            'key_secret' => 'test-secret',
            'webhook_secret' => 'webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1',
        ]]);
        $customer = User::create(['name' => 'Refund Traveler', 'email' => 'provider-refund@example.com', 'role' => 'customer']);
        $booking = Booking::create([
            'reference' => 'SDPROVIDERREFUND',
            'user_id' => $customer->id,
            'type' => 'package',
            'status' => 'confirmed',
            'title' => 'Refundable package',
            'total_amount' => 75,
            'travel_at' => now()->addDays(10),
        ]);
        $booking->paymentTransactions()->create([
            'user_id' => $customer->id,
            'provider' => 'razorpay',
            'merchant_reference' => 'SDPROVIDERREFUNDPAY',
            'provider_order_id' => 'order_provider_refund',
            'provider_payment_id' => 'pay_provider_refund',
            'amount_minor' => 7500,
            'currency' => 'INR',
            'status' => 'captured',
        ]);
        Http::fake([
            'api.razorpay.com/v1/payments/pay_provider_refund/refund' => Http::response([
                'id' => 'rfnd_provider_refund',
                'status' => 'processed',
                'amount' => 7500,
            ]),
        ]);

        $this->actingAs($customer)->post('/bookings/'.$booking->id.'/cancel', ['refund_to' => 'provider'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Booking cancelled and the refund was completed.');
        $this->assertSame('refunded', $booking->fresh()->status);
        $this->assertSame('refunded', $booking->paymentTransactions()->firstOrFail()->status);
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/payments/pay_provider_refund/refund'));
    }

    public function test_bus_cancellation_uses_supplier_partial_refund_and_reconciles_payment_once(): void
    {
        config(['services.travel.bus' => [
            'base_url' => 'https://bus.supplier.example',
            'username' => 'bus-user',
            'password' => 'bus-password',
        ]]);
        config(['services.payments.razorpay' => [
            'key_id' => 'rzp_test_id',
            'key_secret' => 'test-secret',
            'webhook_secret' => 'webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1',
        ]]);
        $customer = User::create(['name' => 'Bus Refund Traveler', 'email' => 'bus-refund@example.com', 'role' => 'customer']);
        $booking = Booking::create([
            'reference' => 'SDBUSREFUND01',
            'user_id' => $customer->id,
            'type' => 'bus',
            'status' => 'confirmed',
            'title' => 'Highland Coaches · seat A1',
            'details' => ['provider' => 'bus', 'seat_numbers' => ['A1']],
            'pnr' => 'BUSPNR123',
            'total_amount' => 75,
            'travel_at' => now()->addDays(3),
        ]);
        $booking->paymentTransactions()->create([
            'user_id' => $customer->id,
            'provider' => 'razorpay',
            'merchant_reference' => 'SDBUSREFUNDPAY',
            'provider_order_id' => 'order_bus_refund',
            'provider_payment_id' => 'pay_bus_refund',
            'amount_minor' => 7500,
            'currency' => 'INR',
            'status' => 'captured',
        ]);
        Http::fake(function (ClientRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/cancel_booking.json') {
                return Http::response(['result' => ['status' => 'CANCELLED', 'refund_amount' => '35.00']]);
            }
            if ($path === '/v1/payments/pay_bus_refund/refund') {
                return Http::response(['id' => 'rfnd_bus_partial', 'status' => 'processed', 'amount' => 3500]);
            }

            return Http::response(['message' => 'Unexpected cancellation request'], 404);
        });

        $this->actingAs($customer)->post('/bookings/'.$booking->id.'/cancel', ['refund_to' => 'provider'])
            ->assertRedirect();
        $this->assertSame('cancelled', $booking->fresh()->status);
        $transaction = $booking->paymentTransactions()->firstOrFail();
        $this->assertSame('partially_refunded', $transaction->status);
        $this->assertSame(3500, $transaction->refunded_amount_minor);
        $this->assertSame('cancelled', $booking->fresh()->details['supplier_cancellation_status']);
        $this->assertDatabaseHas('wallet_transactions', [
            'reference' => 'provider-refund:SDBUSREFUNDPAY:rfnd_bus_partial',
            'amount' => '35.00',
            'status' => 'completed',
        ]);

        $this->actingAs($customer)->post('/bookings/'.$booking->id.'/cancel', ['refund_to' => 'provider'])
            ->assertRedirect()->assertSessionHasErrors('booking');
        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/api/cancel_booking.json'));
    }

    public function test_supplier_confirmed_zero_refund_still_marks_travel_booking_cancelled(): void
    {
        config(['services.travel.bus' => [
            'base_url' => 'https://bus.supplier.example',
            'username' => 'bus-user',
            'password' => 'bus-password',
        ]]);
        $customer = User::create(['name' => 'No Refund Traveler', 'email' => 'no-refund@example.com', 'role' => 'customer']);
        $booking = Booking::create([
            'reference' => 'SDBUSNOREFUND',
            'user_id' => $customer->id,
            'type' => 'bus',
            'status' => 'confirmed',
            'title' => 'Non-refundable bus ticket',
            'details' => ['provider' => 'bus', 'seat_numbers' => ['B2']],
            'pnr' => 'BUSPNR456',
            'total_amount' => 50,
            'travel_at' => now()->addDays(3),
        ]);
        $transaction = $booking->paymentTransactions()->create([
            'user_id' => $customer->id,
            'provider' => 'wallet',
            'merchant_reference' => 'SDBUSNOREFUNDPAY',
            'amount_minor' => 5000,
            'currency' => 'INR',
            'status' => 'captured',
        ]);
        Http::fake([
            'bus.supplier.example/api/cancel_booking.json' => Http::response([
                'result' => ['status' => 'CANCELLED', 'refund_amount' => '0.00'],
            ]),
        ]);

        $this->actingAs($customer)->post('/bookings/'.$booking->id.'/cancel', ['refund_to' => 'wallet'])
            ->assertRedirect();

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame('cancelled', $booking->fresh()->details['supplier_cancellation_status']);
        $this->assertSame('captured', $transaction->fresh()->status);
        $this->assertDatabaseMissing('wallet_transactions', ['type' => 'refund']);
    }

    public function test_hotel_owner_rejection_refunds_wallet_payment_and_is_entity_scoped(): void
    {
        $owner = User::create(['name' => 'Property Owner', 'email' => 'owner-refund@example.com', 'role' => 'hotel_owner']);
        $customer = User::create(['name' => 'Hotel Guest', 'email' => 'guest-refund@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Owner Stay', 'slug' => 'owner-stay']);
        $hotel = Hotel::create([
            'destination_id' => $destination->id,
            'owner_user_id' => $owner->id,
            'name' => 'Owner Stay Inn',
            'slug' => 'owner-stay-inn',
            'approval_status' => 'approved',
        ]);
        $room = HotelRoom::create([
            'hotel_id' => $hotel->id,
            'name' => 'Queen Room',
            'capacity' => 2,
            'inventory' => 1,
            'price_per_night' => 100,
        ]);
        $booking = Booking::create([
            'reference' => 'SDHOTELREJECT',
            'user_id' => $customer->id,
            'destination_id' => $destination->id,
            'type' => 'hotel',
            'status' => 'confirmed',
            'title' => 'Owner Stay Inn · Queen Room',
            'details' => ['hotel_id' => $hotel->id, 'room_id' => $room->id],
            'total_amount' => 100,
            'travel_at' => now()->addDays(3),
        ]);
        $booking->hotelReservation()->create([
            'hotel_room_id' => $room->id,
            'check_in' => now()->addDays(3)->toDateString(),
            'check_out' => now()->addDays(4)->toDateString(),
            'guests' => 1,
            'quantity' => 1,
            'status' => 'confirmed',
        ]);
        $booking->paymentTransactions()->create([
            'user_id' => $customer->id,
            'provider' => 'wallet',
            'merchant_reference' => 'SDHOTELREJECTPAY',
            'amount_minor' => 10000,
            'currency' => 'INR',
            'status' => 'captured',
        ]);
        Wallet::create(['user_id' => $customer->id, 'balance' => 0]);

        $otherOwner = User::create(['name' => 'Other Owner', 'email' => 'other-owner@example.com', 'role' => 'hotel_owner']);
        $this->actingAs($otherOwner)->post('/erp/bookings/'.$booking->id.'/reject')->assertForbidden();

        $this->actingAs($owner)->post('/erp/bookings/'.$booking->id.'/reject')
            ->assertRedirect()
            ->assertSessionHas('status', 'Booking rejected and payment refunded.');
        $this->assertSame('refunded', $booking->fresh()->status);
        $this->assertSame('100.00', Wallet::where('user_id', $customer->id)->value('balance'));
        $this->assertDatabaseHas('hotel_room_reservations', ['booking_id' => $booking->id, 'status' => 'cancelled']);
    }

    public function test_each_staff_role_can_open_its_portal(): void
    {
        $portals = [
            'super_admin' => '/super-admin',
            'admin' => '/admin',
            'cms' => '/cms-panel',
            'seo' => '/seo-panel',
            'qc' => '/qc-panel',
            'bdm' => '/bdm-panel',
            'zonal_officer' => '/bdm-panel',
            'hotel_owner' => '/hotel-erp',
            'temple_admin' => '/temple-erp',
            'gate_scanner' => '/scanner-portal',
            'support_agent' => '/support-desk',
        ];

        foreach ($portals as $role => $path) {
            $user = User::create(['name' => $role, 'email' => "{$role}@example.com", 'role' => $role]);
            $response = $this->actingAs($user)->get($path);
            $this->assertSame(200, $response->status(), "{$role} portal returned {$response->status()}.");
        }
    }

    public function test_firebase_verified_phone_creates_a_customer_session(): void
    {
        config(['services.firebase.api_key' => 'firebase-test-key']);
        Http::fake([
            'identitytoolkit.googleapis.com/*' => Http::response([
                'users' => [['localId' => 'firebase-user-123', 'phoneNumber' => '+14155550123']],
            ]),
        ]);

        $this->postJson('/auth/firebase-verify', ['id_token' => 'verified-token'])
            ->assertOk()
            ->assertJsonPath('redirect', route('account'));

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'firebase_uid' => 'firebase-user-123',
            'phone' => '+14155550123',
            'role' => 'customer',
        ]);
    }

    public function test_qr_pass_can_only_be_used_once_for_a_confirmed_booking(): void
    {
        $scanner = User::create(['name' => 'Gate', 'email' => 'gate@example.com', 'role' => 'gate_scanner']);
        $customer = User::create(['name' => 'Traveler', 'email' => 'traveler@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Test Shrine', 'slug' => 'test-shrine']);
        $booking = Booking::create([
            'reference' => 'SDTEST001',
            'user_id' => $customer->id,
            'destination_id' => $destination->id,
            'type' => 'vip_darshan',
            'status' => 'confirmed',
            'title' => 'Morning Darshan',
            'total_amount' => 100,
        ]);
        $service = app(QrTokenService::class);
        $token = $service->issue($booking);

        $this->assertSame(
            ['valid' => true, 'reason' => 'allowed', 'booking_reference' => 'SDTEST001'],
            $service->consume($token, $scanner->id, 'gate-1'),
        );
        $this->assertSame(
            ['valid' => false, 'reason' => 'already_scanned'],
            $service->consume($token, $scanner->id, 'gate-1'),
        );
        $this->assertDatabaseHas('qr_passes', ['booking_id' => $booking->id, 'is_used' => true]);
    }

    public function test_darshan_request_is_not_confirmed_or_counted_without_payment(): void
    {
        $customer = User::create(['name' => 'Traveler', 'email' => 'traveler@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Test Shrine', 'slug' => 'test-shrine']);
        $slot = TempleSlot::create([
            'destination_id' => $destination->id,
            'type' => 'vip_darshan',
            'label' => 'Morning Darshan',
            'slot_date' => now()->addDays(3)->toDateString(),
            'starts_at' => '06:00:00',
            'ends_at' => '08:00:00',
            'quota' => 3,
            'price' => 250,
        ]);

        $this->actingAs($customer)->post('/bookings/darshan', ['slot_id' => $slot->id])
            ->assertRedirect(route('account'));

        $this->assertDatabaseHas('bookings', [
            'user_id' => $customer->id,
            'destination_id' => $destination->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('temple_slots', ['id' => $slot->id, 'booked_count' => 0]);
    }

    public function test_arzi_fulfillment_requires_each_stage_and_tracking_before_dispatch(): void
    {
        $customer = User::create(['name' => 'Traveler', 'email' => 'traveler@example.com', 'role' => 'customer']);
        $destination = Destination::create(['name' => 'Test Shrine', 'slug' => 'test-shrine']);
        $templeAdmin = User::create([
            'name' => 'Temple',
            'email' => 'temple@example.com',
            'role' => 'temple_admin',
            'parent_entity_id' => $destination->id,
        ]);

        $this->actingAs($customer)->post('/arzi', [
            'destination_id' => $destination->id,
            'devotee_name' => 'A Devotee',
            'prayer_text' => 'May the journey be safe.',
        ])->assertRedirect(route('account'));

        $arzi = ArziRequest::firstOrFail();
        $path = "/temple-erp/arzi/{$arzi->id}/advance";
        $this->actingAs($templeAdmin)->post($path, ['status' => 'prasad_dispatched'])
            ->assertSessionHasErrors('status');
        $this->assertSame('received', $arzi->fresh()->status);

        $this->post($path, ['status' => 'offered_at_sanctum'])->assertRedirect();
        $this->post($path, ['status' => 'prasad_dispatched'])->assertSessionHasErrors('prasad_tracking_number');
        $this->post($path, ['status' => 'prasad_dispatched', 'prasad_tracking_number' => 'TRACK-001'])
            ->assertRedirect();
        $this->post($path, ['status' => 'delivered'])->assertRedirect();
        $this->assertSame('delivered', $arzi->fresh()->status);
    }

    public function test_hotel_and_temple_staff_are_scoped_to_their_own_entities(): void
    {
        $destination = Destination::create(['name' => 'First Shrine', 'slug' => 'first-shrine']);
        $otherDestination = Destination::create(['name' => 'Second Shrine', 'slug' => 'second-shrine']);
        $hotelOwner = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'role' => 'hotel_owner']);
        $otherOwner = User::create(['name' => 'Other Owner', 'email' => 'other-owner@example.com', 'role' => 'hotel_owner']);
        $templeAdmin = User::create([
            'name' => 'Temple Admin',
            'email' => 'temple@example.com',
            'role' => 'temple_admin',
            'parent_entity_id' => $destination->id,
        ]);
        $hotel = Hotel::create([
            'destination_id' => $destination->id,
            'owner_user_id' => $hotelOwner->id,
            'name' => 'Owner Hotel',
            'slug' => 'owner-hotel',
        ]);
        $room = HotelRoom::create([
            'hotel_id' => $hotel->id,
            'name' => 'Double room',
            'capacity' => 2,
            'inventory' => 8,
            'price_per_night' => 1500,
        ]);

        $this->actingAs($otherOwner)->post("/hotel-erp/rooms/{$room->id}/inventory", [
            'inventory' => 99,
        ])->assertForbidden();
        $this->assertSame(8, $room->fresh()->inventory);

        $this->actingAs($templeAdmin)->post('/temple-erp/slots', [
            'destination_id' => $otherDestination->id,
            'type' => 'vip_darshan',
            'label' => 'Morning Darshan',
            'slot_date' => now()->addDays(3)->toDateString(),
            'starts_at' => '06:00',
            'ends_at' => '07:00',
            'quota' => 10,
            'price' => 100,
        ])->assertForbidden();
        $this->assertDatabaseCount('temple_slots', 0);

        $this->actingAs($hotelOwner)->post("/hotel-erp/rooms/{$room->id}/inventory", [
            'inventory' => 4,
        ])->assertRedirect();
        $this->assertSame(4, $room->fresh()->inventory);
    }
}
