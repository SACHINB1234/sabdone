<div class="mt-8 grid gap-4">
    @if($type === 'flight')
        @forelse(($providerResults['data'] ?? []) as $offer)
            @php($segment = $offer['itineraries'][0]['segments'][0] ?? [])
            <article class="rounded-2xl bg-white p-5 shadow-sm">
                <div class="flex flex-wrap justify-between gap-3">
                    <div><h2 class="font-bold">{{ $segment['departure']['iataCode'] ?? 'Flight' }} → {{ $segment['arrival']['iataCode'] ?? '' }}</h2><p class="mt-1 text-sm text-slate-500">{{ $segment['carrierCode'] ?? '' }}{{ $segment['number'] ?? '' }} · {{ $segment['departure']['at'] ?? '' }}</p></div>
                    <p class="font-black">₹{{ number_format((float)($offer['price']['total'] ?? 0), 2) }}</p>
                </div>
                <form method="post" action="{{ route('bookings.travel') }}" class="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    @csrf
                    <input type="hidden" name="provider" value="flight">
                    <input type="hidden" name="offer_json" value="{{ json_encode($offer, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG) }}">
                    <input name="first_name" required maxlength="60" placeholder="First name" class="rounded-lg border p-2 text-sm">
                    <input name="last_name" required maxlength="60" placeholder="Last name" class="rounded-lg border p-2 text-sm">
                    <input type="date" name="date_of_birth" required max="{{ today()->subDay()->toDateString() }}" class="rounded-lg border p-2 text-sm">
                    <select name="gender" required class="rounded-lg border p-2 text-sm"><option value="MALE">Male</option><option value="FEMALE">Female</option></select>
                    <input name="country_calling_code" value="91" required inputmode="numeric" placeholder="Calling code" class="rounded-lg border p-2 text-sm">
                    <input name="phone" required inputmode="tel" placeholder="Phone number" class="rounded-lg border p-2 text-sm">
                    <input type="email" name="email" required placeholder="Email" class="rounded-lg border p-2 text-sm">
                    <button class="rounded-lg bg-cosmic px-4 py-2 text-sm font-bold text-white">Recheck fare &amp; continue</button>
                </form>
            </article>
        @empty
            <p class="rounded-xl bg-white p-5 text-sm text-slate-500">No flight offers were returned for these criteria.</p>
        @endforelse
    @elseif($type === 'train')
        @forelse(($providerResults['trains'] ?? []) as $train)
            <article class="rounded-2xl bg-white p-5 shadow-sm">
                <h2 class="font-bold">{{ $train['trainNumber'] ?? '' }} · {{ $train['trainName'] ?? 'Train' }}</h2>
                <p class="mt-1 text-sm text-slate-500">{{ $train['departureTime'] ?? '' }} → {{ $train['arrivalTime'] ?? '' }} · {{ $train['duration'] ?? '' }}</p>
                <div class="mt-4 grid gap-3">
                    @foreach(($train['classes'] ?? []) as $class)
                        <form method="post" action="{{ route('bookings.travel') }}" class="grid gap-2 rounded-xl border border-slate-100 p-3 sm:grid-cols-2 lg:grid-cols-4">
                            @csrf
                            <input type="hidden" name="provider" value="rail">
                            <input type="hidden" name="train_number" value="{{ $train['trainNumber'] ?? '' }}">
                            <input type="hidden" name="train_name" value="{{ $train['trainName'] ?? 'Train' }}">
                            <input type="hidden" name="source" value="{{ request('source') }}">
                            <input type="hidden" name="destination" value="{{ request('destination') }}">
                            <input type="hidden" name="journey_date" value="{{ request('journeyDate') }}">
                            <input type="hidden" name="quota" value="{{ request('quota', 'GN') }}">
                            <input type="hidden" name="class_code" value="{{ $class['classCode'] ?? '' }}">
                            <input type="hidden" name="boarding_station" value="{{ request('source') }}">
                            <div class="self-center text-sm"><strong>{{ $class['classCode'] ?? 'Class' }}</strong> · ₹{{ number_format((float)($class['fare'] ?? 0), 2) }} · {{ $class['availability'] ?? '' }}</div>
                            <input name="passengers[0][name]" required maxlength="120" placeholder="Passenger name" class="rounded-lg border p-2 text-sm">
                            <input type="number" name="passengers[0][age]" required min="1" max="120" placeholder="Age" class="rounded-lg border p-2 text-sm">
                            <select name="passengers[0][gender]" required class="rounded-lg border p-2 text-sm"><option value="M">Male</option><option value="F">Female</option><option value="O">Other</option></select>
                            <select name="passengers[0][berth_preference]" class="rounded-lg border p-2 text-sm"><option value="">Any berth</option>@foreach(['LB'=>'Lower','MB'=>'Middle','UB'=>'Upper','SL'=>'Side lower','SU'=>'Side upper'] as $value=>$label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
                            <input name="mobile" required inputmode="tel" placeholder="Mobile number" class="rounded-lg border p-2 text-sm">
                            <input type="email" name="email" required placeholder="Email" class="rounded-lg border p-2 text-sm">
                            <button class="rounded-lg bg-cosmic px-4 py-2 text-sm font-bold text-white">Lock fare &amp; continue</button>
                        </form>
                    @endforeach
                </div>
            </article>
        @empty
            <p class="rounded-xl bg-white p-5 text-sm text-slate-500">No trains were returned for these criteria.</p>
        @endforelse
    @elseif($type === 'bus' && request('schedule_id'))
        @php($busData = $providerResults['result'] ?? [])
        <article class="rounded-2xl bg-white p-5 shadow-sm">
            <h2 class="font-bold">{{ request('operator_name', 'Select a bus seat') }}</h2>
            <p class="mt-1 text-sm text-slate-500">Choose an available seat. The provider will recheck the layout and hold it before SabDone checkout.</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                @forelse(($busData['seat_layout'] ?? []) as $seat)
                    @if($seat['is_available'] ?? false)
                        <form method="post" action="{{ route('bookings.travel') }}" class="rounded-xl border border-slate-100 p-3">
                            @csrf
                            <input type="hidden" name="provider" value="bus">
                            <input type="hidden" name="schedule_id" value="{{ request('schedule_id') }}">
                            <input type="hidden" name="operator_name" value="{{ request('operator_name', 'Bus') }}">
                            <input type="hidden" name="travel_date" value="{{ request('travel_date') }}">
                            <input type="hidden" name="seat_no" value="{{ $seat['seat_no'] ?? '' }}">
                            <div class="flex justify-between"><strong>Seat {{ $seat['seat_no'] }}</strong><strong>₹{{ number_format((float)($seat['total_fare'] ?? $seat['fare'] ?? 0), 2) }}</strong></div>
                            <div class="mt-3 grid gap-2">
                                <select name="title" class="rounded-lg border p-2 text-sm"><option>Mr</option><option>Ms</option><option>Mrs</option></select>
                                <input name="passenger_name" required maxlength="120" placeholder="Passenger name" class="rounded-lg border p-2 text-sm">
                                <input type="number" name="age" required min="1" max="120" placeholder="Age" class="rounded-lg border p-2 text-sm">
                                <input name="mobile" required inputmode="tel" placeholder="Mobile number" class="rounded-lg border p-2 text-sm">
                                <input type="email" name="email" required placeholder="Email" class="rounded-lg border p-2 text-sm">
                                <select name="boarding_stage" required class="rounded-lg border p-2 text-sm"><option value="">Boarding point</option>@foreach(($busData['boarding_stages'] ?? []) as $stage)<option value="{{ $stage['id'] }}">{{ $stage['name'] }} · {{ $stage['time'] ?? '' }}</option>@endforeach</select>
                                <select name="drop_stage" required class="rounded-lg border p-2 text-sm"><option value="">Drop point</option>@foreach(($busData['dropping_stages'] ?? []) as $stage)<option value="{{ $stage['id'] }}">{{ $stage['name'] }} · {{ $stage['time'] ?? '' }}</option>@endforeach</select>
                                <button class="rounded-lg bg-cosmic px-4 py-2 text-sm font-bold text-white">Hold seat &amp; continue</button>
                            </div>
                        </form>
                    @endif
                @empty
                    <p class="text-sm text-slate-500">No seat map was returned.</p>
                @endforelse
            </div>
        </article>
    @else
        @forelse(($providerResults['result'] ?? []) as $schedule)
            <article class="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white p-5 shadow-sm">
                <div><h2 class="font-bold">{{ $schedule['operator_name'] ?? 'Bus service' }} · {{ $schedule['bus_type'] ?? '' }}</h2><p class="mt-1 text-sm text-slate-500">{{ $schedule['dep_time'] ?? '' }} → {{ $schedule['arr_time'] ?? '' }} · {{ $schedule['available_seats'] ?? 0 }} seats available</p><p class="mt-1 text-xs text-slate-500">Published fare range: {{ $schedule['fare_str'] ?? 'Check seat layout' }}</p></div>
                <a class="rounded-lg bg-cosmic px-4 py-2 text-sm font-bold text-white" href="{{ route('search', ['type'=>'bus','origin_id'=>request('origin_id'),'destination_id'=>request('destination_id'),'travel_date'=>request('travel_date'),'schedule_id'=>$schedule['id'],'operator_name'=>$schedule['operator_name'] ?? 'Bus']) }}">Choose seat</a>
            </article>
        @empty
            <p class="rounded-xl bg-white p-5 text-sm text-slate-500">No bus schedules were returned for these criteria.</p>
        @endforelse
    @endif
</div>
