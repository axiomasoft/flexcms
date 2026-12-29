<img
    src="{{ $src }}"
    alt="{{ $alt }}"
    @if ($width !== null) width="{{ $width }}" @endif
    @if ($height !== null) height="{{ $height }}" @endif
    @if ($srcset !== null) srcset="{{ $srcset }}" @endif
    @if ($sizes !== null) sizes="{{ $sizes }}" @endif
    loading="{{ $safeLoading() }}"
    decoding="async"
    style="{{ $objectPosition() }}"
    @if ($class !== null) class="{{ $class }}" @endif
>
