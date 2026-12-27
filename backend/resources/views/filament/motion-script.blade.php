@php($file = public_path('js/motion/admin.js'))
@if (is_file($file))
    <script type="module" src="{{ asset('js/motion/admin.js') }}?v={{ filemtime($file) }}"></script>
@endif
