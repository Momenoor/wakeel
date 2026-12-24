{{-- A sheet opened by a Print button: the browser's print window with it, not after a second click. --}}
<script>
    window.addEventListener('load', () => setTimeout(() => window.print(), 300));
</script>
