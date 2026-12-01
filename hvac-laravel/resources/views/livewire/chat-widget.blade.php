<div class="fixed bottom-4 right-4 z-50 flex flex-col items-end gap-3"
     x-data
     x-init="$watch('$wire.transcript', () => $nextTick(() => { const el = $refs.log; if (el) el.scrollTop = el.scrollHeight }))">
    @if ($open)
        <div class="flex h-[32rem] max-h-[80vh] w-[22rem] max-w-[calc(100vw-2rem)] flex-col overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-slate-200"
             role="dialog" aria-label="Chat with us">
            <div class="flex items-center justify-between bg-sky-700 px-4 py-3 text-white">
                <div>
                    <p class="font-semibold">AC Installation Help</p>
                    <p class="text-xs text-sky-200">English ya Roman Urdu mein poochein</p>
                </div>
                <div class="flex items-center gap-2">
                    <button wire:click="restart" class="rounded px-2 py-1 text-xs text-sky-100 hover:bg-white/10" title="Start a new chat">New</button>
                    <button wire:click="toggle" class="rounded px-2 py-1 hover:bg-white/10" aria-label="Close chat">✕</button>
                </div>
            </div>

            <div x-ref="log" class="flex-1 space-y-3 overflow-y-auto bg-slate-50 p-4 text-sm" aria-live="polite">
                @if (empty($transcript))
                    <div class="max-w-[85%] rounded-2xl rounded-bl-sm bg-white px-3 py-2 shadow-sm ring-1 ring-slate-200">
                        Assalam o Alaikum! Ask me about AC installation charges, timing or warranty, or book an installation.
                    </div>
                @endif
                @foreach ($transcript as $i => $m)
                    <div wire:key="msg-{{ $i }}" class="flex {{ $m['role'] === 'user' ? 'justify-end' : 'justify-start' }}">
                        <div class="max-w-[85%] whitespace-pre-line rounded-2xl px-3 py-2 {{ $m['role'] === 'user' ? 'rounded-br-sm bg-sky-700 text-white' : 'rounded-bl-sm bg-white shadow-sm ring-1 ring-slate-200' }}">{{ $m['text'] }}</div>
                    </div>
                @endforeach
                <div wire:loading wire:target="send,askForHuman" class="text-xs text-slate-500">Typing...</div>
            </div>

            <form wire:submit="send" class="border-t border-slate-200 p-3">
                <div class="flex gap-2">
                    <input type="text" wire:model="input" maxlength="1000" placeholder="Type your message..." autocomplete="off"
                           class="flex-1 rounded-lg border-slate-300 text-sm focus:border-sky-500 focus:ring-sky-500" aria-label="Message">
                    <button type="submit" wire:loading.attr="disabled" class="rounded-lg bg-sky-700 px-3 py-2 text-sm font-semibold text-white hover:bg-sky-800 disabled:opacity-50">Send</button>
                </div>
                <button type="button" wire:click="askForHuman" class="mt-2 text-xs text-sky-700 underline hover:text-sky-900">Talk to a person</button>
            </form>
        </div>
    @endif

    <button wire:click="toggle" class="flex h-14 w-14 items-center justify-center rounded-full bg-sky-700 text-2xl text-white shadow-lg hover:bg-sky-800"
            aria-label="{{ $open ? 'Close chat' : 'Open chat' }}">
        {{ $open ? '✕' : '💬' }}
    </button>
</div>
