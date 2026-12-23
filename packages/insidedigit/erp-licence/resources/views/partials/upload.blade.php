{{--
 | The licence file upload on /licence (POST licence.upload), for the signed-
 | in licence administrator. When the file is refused, the error says which
 | check failed - never which web address the file was for.
--}}
@php $hasError = $errors->has('licence_file'); @endphp
<form method="POST" action="{{ route('licence.upload') }}" enctype="multipart/form-data" class="flex flex-col gap-5"
      onsubmit="const b = this.querySelector('button[type=submit]'); b.disabled = true; b.textContent = @js(__('Checking the file…'));">
    @csrf
    <div class="flex flex-col gap-2">
        <span class="t-overline text-ink-muted" id="licence_file-label">{{ __('Licence file (.lic)') }}</span>
        <div class="flex flex-wrap items-center gap-3 border-b pb-3 {{ $hasError ? 'border-error' : 'border-line-strong' }}">
            <label for="licence_file"
                class="t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:bg-surface-sunk has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-copper">
                {{ __('Choose file') }}
                <input id="licence_file" name="licence_file" type="file" accept=".lic" required class="sr-only"
                    aria-labelledby="licence_file-label"
                    @if ($hasError) aria-invalid="true" aria-describedby="licence_file-error" @endif
                    onchange="this.closest('form').querySelector('[data-file-name]').textContent = this.files[0] ? this.files[0].name : @js(__('No file chosen'))">
            </label>
            <span class="min-w-0 flex-1 truncate font-mono text-sm text-ink-soft" data-file-name>{{ __('No file chosen') }}</span>
        </div>
        @error('licence_file')
            <p id="licence_file-error" class="font-mono text-sm leading-5 tracking-[0.03em] text-error" role="alert">{{ $message }}</p>
        @enderror
    </div>
    <x-button type="submit" block>{{ __('Upload licence file') }}</x-button>
</form>
