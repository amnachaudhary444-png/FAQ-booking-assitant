<x-layouts.app title="Admin - bookings and callbacks">
    <main class="mx-auto max-w-6xl space-y-10 px-4 py-8">
        <h1 class="text-2xl font-bold">Bookings &amp; callbacks</h1>

        <section>
            <h2 class="mb-3 text-lg font-semibold">Open callback requests ({{ $callbacks->count() }})</h2>
            <div class="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-100 text-xs uppercase text-slate-600">
                        <tr><th class="px-3 py-2">#</th><th class="px-3 py-2">When</th><th class="px-3 py-2">Name</th><th class="px-3 py-2">Phone</th><th class="px-3 py-2">Message</th><th class="px-3 py-2"></th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($callbacks as $c)
                            <tr>
                                <td class="px-3 py-2">{{ $c->id }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">{{ $c->created_at->format('d M, g:i A') }}</td>
                                <td class="px-3 py-2">{{ $c->name }}</td>
                                <td class="px-3 py-2"><a class="text-sky-700 underline" href="tel:{{ $c->phone }}">{{ $c->phone }}</a></td>
                                <td class="px-3 py-2">{{ $c->message }}</td>
                                <td class="px-3 py-2">
                                    <form method="POST" action="{{ route('admin.callbacks.done', $c) }}">@csrf
                                        <button class="rounded bg-emerald-600 px-2 py-1 text-xs text-white">Done</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-3 py-4 text-slate-500">No open callbacks.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section>
            <h2 class="mb-3 text-lg font-semibold">Upcoming and recent appointments</h2>
            <div class="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-100 text-xs uppercase text-slate-600">
                        <tr><th class="px-3 py-2">#</th><th class="px-3 py-2">Date</th><th class="px-3 py-2">Time</th><th class="px-3 py-2">Tonnage</th><th class="px-3 py-2">Name</th><th class="px-3 py-2">Phone</th><th class="px-3 py-2">Address</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Source</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($appointments as $a)
                            <tr>
                                <td class="px-3 py-2">{{ $a->id }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">{{ $a->date->format('D d M Y') }}</td>
                                <td class="px-3 py-2">{{ \Carbon\Carbon::parse($a->time)->format('g:i A') }}</td>
                                <td class="px-3 py-2">{{ $a->tonnage }}</td>
                                <td class="px-3 py-2">{{ $a->name }}</td>
                                <td class="px-3 py-2">{{ $a->phone }}</td>
                                <td class="px-3 py-2">{{ $a->address }}</td>
                                <td class="px-3 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs {{ ['confirmed' => 'bg-emerald-100 text-emerald-800', 'failed' => 'bg-red-100 text-red-800'][$a->status] ?? 'bg-slate-100' }}">{{ $a->status }}</span>
                                </td>
                                <td class="px-3 py-2">{{ $a->source }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="px-3 py-4 text-slate-500">No appointments yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</x-layouts.app>
