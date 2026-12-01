<div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
    <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search questions..."
           class="mb-4 w-full rounded-lg border-slate-300 text-sm focus:border-sky-500 focus:ring-sky-500">

    <div class="divide-y divide-slate-100">
        @forelse ($faqs as $faq)
            <details class="group py-3" wire:key="faq-{{ $faq->id }}">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-medium">
                    <span>{{ $faq->question }}</span>
                    <span class="text-sky-600 transition group-open:rotate-45">+</span>
                </summary>
                <p class="mt-2 text-sm text-slate-600">{{ $faq->answer }}</p>
            </details>
        @empty
            <p class="py-3 text-sm text-slate-500">No matching questions. Ask in the chat and we'll confirm.</p>
        @endforelse
    </div>
</div>
