/*
 | Form draft
 |
 | A long form (a student's seven steps) keeps what has been typed in the
 | browser's sessionStorage, so a reload, a slip of the back button or a
 | ?step= change does not throw away ten minutes of admission. The draft
 | belongs to the page it was typed on: going to any other page drops it
 | (forgetOtherDrafts, run on every page load), and so does saving, which
 | always ends on another page.
 |
 | sessionStorage is per tab and gone when the tab closes; nothing here leaves
 | the browser. The server decides what a draft may set (RemembersDraft).
 */

const PREFIX = 'form-draft:'

const keyFor = (path = window.location.pathname) => PREFIX + path

function storage() {
    try {
        return window.sessionStorage
    } catch {
        return null
    }
}

/** Drop every draft that does not belong to the page now open. */
export function forgetOtherDrafts() {
    const store = storage()
    if (! store) return

    const keep = keyFor()

    for (let i = store.length - 1; i >= 0; i--) {
        const key = store.key(i)
        if (key?.startsWith(PREFIX) && key !== keep) store.removeItem(key)
    }
}

export default function formDraft() {
    return {
        init() {
            const store = storage()
            if (! store) return

            const key = keyFor()
            let saved = null

            try {
                saved = JSON.parse(store.getItem(key) || 'null')
            } catch {
                store.removeItem(key)
            }

            if (saved?.form) {
                this.$wire.restoreDraft(saved.form, saved.passed ?? [])
            }

            const remember = () => {
                try {
                    store.setItem(key, JSON.stringify({
                        form: this.$wire.form,
                        passed: this.$wire.passed ?? [],
                    }))
                } catch {
                    // Full or blocked storage: the form still works, it just
                    // will not survive a reload.
                }
            }

            // Typing updates $wire.form in the browser before the server hears
            // of it, so remember on input as well as after each round trip.
            let timer = null
            this.$el.addEventListener('input', () => {
                clearTimeout(timer)
                timer = setTimeout(remember, 400)
            })
            this.$el.addEventListener('change', remember)

            window.Livewire?.hook?.('commit', ({ component, succeed }) => {
                if (component.id !== this.$wire.$id) return
                succeed(() => queueMicrotask(remember))
            })
        },
    }
}
