{{--
 | The installation key (IK1-…), for the licence administrator to copy and
 | send to Insidedigit. One long string - wrapped anywhere, in monospace -
 | and one Copy button that copies the whole of it. Plain script, not
 | Alpine: /licence uses the sign-in layout, which loads no Livewire. The
 | clipboard API needs https; on plain http the key is selected instead,
 | ready for Ctrl+C.
 |
 | Expects: $key (string).
--}}
<div class="border border-line bg-surface-sunk px-4 py-4 sm:px-5" data-licence-key-box>
    <div class="flex items-center justify-between gap-3">
        <p class="t-overline text-ink-muted" id="licence-key-label">{{ __('Installation key') }}</p>
        <button type="button"
            class="u-btn u-btn-light t-label inline-flex h-9 shrink-0 items-center border border-line-strong bg-transparent px-3 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text"
            data-copied="{{ __('Copied') }}" data-selected="{{ __('Selected – press Ctrl+C') }}"
            onclick="(function (b) {
                const out = b.closest('[data-licence-key-box]').querySelector('[data-installation-key]');
                const done = (t) => { const old = b.dataset.label || b.textContent; b.dataset.label = old; b.textContent = t; setTimeout(() => b.textContent = old, 2000); };
                const select = () => { const r = document.createRange(); r.selectNodeContents(out); const s = getSelection(); s.removeAllRanges(); s.addRange(r); done(b.dataset.selected); };
                if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(out.textContent.trim()).then(() => done(b.dataset.copied), select); } else { select(); }
            })(this)">{{ __('Copy') }}</button>
    </div>
    <output class="mt-3 block font-mono text-sm leading-6 break-all text-ink select-all" aria-labelledby="licence-key-label" data-installation-key>{{ $key }}</output>
</div>
