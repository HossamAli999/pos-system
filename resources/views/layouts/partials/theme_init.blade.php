{{-- Dark mode (header toggle, kept in this browser's localStorage). Runs
     before the stylesheets load so the page never flashes white. --}}
<script>
    try {
        if (localStorage.getItem('pos-theme') === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    } catch (e) {}
</script>
