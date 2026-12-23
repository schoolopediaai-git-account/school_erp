/**
 * One assistant reply in the chat widget (livewire/chatbot/chat-drawer).
 *
 * A reply that has just arrived types itself out: a short "typing…" pause,
 * then the text a few characters at a time - fast, and capped so a long
 * answer is finished in about 1.5 s. Its steps, links and chips appear once
 * the text is done. A reply restored from the session (`fresh` false) or a
 * person who asked for reduced motion gets everything at once.
 *
 * The text is written with textContent, never innerHTML: it came from the
 * server as plain text and stays plain text. Line breaks are kept by the
 * element's `white-space: pre-line`.
 */
export default function chatTyping(fresh = false) {
    return {
        typing: false,
        done: true,

        init() {
            const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

            if (!fresh || reduced) {
                return;
            }

            const el = this.$refs.text;

            // From data-text, not textContent: Livewire can morph the bubble
            // and start this again after the text was already emptied below.
            const text = el.dataset.text ?? el.textContent;

            this.done = false;
            this.typing = true;
            el.textContent = '';
            this.$dispatch('chatbot-grew');

            setTimeout(() => {
                this.typing = false;

                // ~20 ms a character, but never more than ~1.5 s in all.
                const tick = 16;
                const total = Math.min(text.length * 20, 1500);
                const perTick = Math.max(1, Math.ceil((text.length * tick) / Math.max(total, tick)));
                let shown = 0;

                const timer = setInterval(() => {
                    shown = Math.min(text.length, shown + perTick);
                    el.textContent = text.slice(0, shown);
                    this.$dispatch('chatbot-grew');

                    if (shown >= text.length) {
                        clearInterval(timer);
                        this.done = true;
                        this.$nextTick(() => this.$dispatch('chatbot-grew'));
                    }
                }, tick);
            }, 450);
        },
    };
}
