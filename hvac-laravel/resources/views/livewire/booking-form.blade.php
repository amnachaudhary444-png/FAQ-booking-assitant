<div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
    @if ($confirmed)
        <div class="mb-4 rounded-lg bg-emerald-50 p-4 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">
            <p class="font-semibold">Booking confirmed (#{{ $confirmed['appointment_id'] }})</p>
            <p class="mt-1">{{ $confirmed['tonnage'] }} installation on {{ $confirmed['day'] }}, {{ $confirmed['date'] }} at {{ $confirmed['time_12h'] }}.</p>
            <p class="mt-1">Our team will contact you on {{ $confirmed['phone'] }}.</p>
        </div>
    @endif

    <form wire:submit="book" class="grid gap-4 sm:grid-cols-2">
        <label class="block sm:col-span-2">
            <span class="text-sm font-medium">Name</span>
            <input type="text" wire:model="name" autocomplete="name" class="mt-1 w-full rounded-lg border-slate-300 focus:border-sky-500 focus:ring-sky-500">
            @error('name') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        </label>

        <label class="block">
            <span class="text-sm font-medium">Phone</span>
            <input type="tel" wire:model="phone" placeholder="03001234567" autocomplete="tel" class="mt-1 w-full rounded-lg border-slate-300 focus:border-sky-500 focus:ring-sky-500">
            @error('phone') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        </label>

        <label class="block">
            <span class="text-sm font-medium">AC tonnage</span>
            <select wire:model="tonnage" class="mt-1 w-full rounded-lg border-slate-300 focus:border-sky-500 focus:ring-sky-500">
                @foreach ($tonnages as $t)
                    <option value="{{ $t }}">{{ $t }}</option>
                @endforeach
            </select>
            @error('tonnage') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        </label>

        <label class="block sm:col-span-2">
            <span class="text-sm font-medium">Address</span>
            <textarea wire:model="address" rows="2" autocomplete="street-address" class="mt-1 w-full rounded-lg border-slate-300 focus:border-sky-500 focus:ring-sky-500"></textarea>
            @error('address') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        </label>

        <label class="block">
            <span class="text-sm font-medium">Date</span>
            <input type="date" wire:model="date" class="mt-1 w-full rounded-lg border-slate-300 focus:border-sky-500 focus:ring-sky-500">
            @error('date') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        </label>

        <label class="block">
            <span class="text-sm font-medium">Start time</span>
            <input type="time" wire:model="time" step="1800" class="mt-1 w-full rounded-lg border-slate-300 focus:border-sky-500 focus:ring-sky-500">
            @error('time') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        </label>

        @if ($availability)
            <div class="sm:col-span-2 rounded-lg p-3 text-sm {{ ($availability['available'] ?? false) ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900' }}" role="status">
                @if ($availability['available'] ?? false)
                    {{ $availability['day'] }} {{ $availability['date'] }} at {{ $availability['time_12h'] }} is available. Fill in your details and press Book.
                @else
                    {{ $availability['reason'] ?? $availability['message'] ?? 'Not available.' }}
                    @if (! empty($availability['alternatives']))
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($availability['alternatives'] as $alt)
                                <button type="button" wire:click="pickAlternative('{{ $alt['date'] }}', '{{ $alt['time'] }}')"
                                        class="rounded-full bg-white px-3 py-1 text-xs font-medium ring-1 ring-amber-300 hover:bg-amber-100">
                                    {{ $alt['day'] }} {{ $alt['date'] }}, {{ $alt['time_12h'] }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
        @endif

        @if ($error && ! $availability)
            <p class="sm:col-span-2 text-sm text-red-600">{{ $error }}</p>
        @endif

        <div class="flex gap-3 sm:col-span-2">
            <button type="button" wire:click="checkSlot" wire:loading.attr="disabled"
                    class="rounded-lg bg-white px-4 py-2 text-sm font-semibold text-sky-700 ring-1 ring-sky-300 hover:bg-sky-50 disabled:opacity-50">
                Check availability
            </button>
            <button type="submit" wire:loading.attr="disabled"
                    class="rounded-lg bg-sky-700 px-4 py-2 text-sm font-semibold text-white hover:bg-sky-800 disabled:opacity-50">
                <span wire:loading.remove wire:target="book">Book installation</span>
                <span wire:loading wire:target="book">Booking...</span>
            </button>
        </div>
        <p class="sm:col-span-2 text-xs text-slate-500">Your booking is confirmed only after it is added to our calendar. You'll see a confirmation number here.</p>
    </form>
</div>
