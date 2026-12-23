{{--
    The default user picture (public/images/default-user.svg), for anybody with
    no photograph uploaded - and, swapped in by the browser, for a photograph
    whose file has gone missing, so a list never shows a broken image icon
    (standing rule 6).

    Hidden from screen readers: the name beside it already says who this is.
--}}
<img
    src="{{ asset('images/default-user.svg') }}"
    alt=""
    aria-hidden="true"
    data-photo-fallback
    {{ $attributes->merge(['class' => 'h-full w-full object-cover']) }}
>
