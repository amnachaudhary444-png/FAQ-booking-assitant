<x-layouts.app :title="($policies['business_name'] ?? 'AC Installation').' - '.($policies['location'] ?? '')">
    <header class="bg-sky-700 text-white">
        <div class="mx-auto max-w-5xl px-4 py-10">
            <p class="text-sm uppercase tracking-wide text-sky-200">{{ $policies['location'] ?? '' }}</p>
            <h1 class="mt-1 text-3xl font-bold sm:text-4xl">{{ $policies['business_name'] ?? 'AC Installation' }}</h1>
            <p class="mt-3 max-w-2xl text-sky-100">{{ $policies['services'] ?? '' }}</p>
            <dl class="mt-6 grid gap-3 sm:grid-cols-3">
                <div class="rounded-lg bg-white/10 p-4">
                    <dt class="text-xs uppercase text-sky-200">Installation charges</dt>
                    <dd class="mt-1 font-semibold">
                        1 Ton: {{ $policies['currency'] ?? 'Rs.' }} {{ number_format((int) ($policies['1_ton_charge'] ?? 0)) }}<br>
                        1.5 Ton: {{ $policies['currency'] ?? 'Rs.' }} {{ number_format((int) ($policies['15_ton_charge'] ?? 0)) }}
                    </dd>
                </div>
                <div class="rounded-lg bg-white/10 p-4">
                    <dt class="text-xs uppercase text-sky-200">Timing</dt>
                    <dd class="mt-1 font-semibold">{{ $hours }}</dd>
                </div>
                <div class="rounded-lg bg-white/10 p-4">
                    <dt class="text-xs uppercase text-sky-200">Warranty</dt>
                    <dd class="mt-1 font-semibold">{{ $policies['warranty_days'] ?? '' }} days installation warranty</dd>
                </div>
            </dl>
        </div>
    </header>

    <main class="mx-auto grid max-w-5xl gap-8 px-4 py-10 lg:grid-cols-2">
        <section id="book">
            <h2 class="mb-4 text-xl font-semibold">Book an installation</h2>
            <livewire:booking-form />
        </section>
        <section id="faq">
            <h2 class="mb-4 text-xl font-semibold">Frequently asked questions</h2>
            <livewire:faq-list />
        </section>
    </main>

    <livewire:chat-widget />
</x-layouts.app>
