<script>
    (function () {
        try {
            var theme = localStorage.getItem('fila_theme');
            if (theme === 'dark' || theme === 'light') {
                document.body.setAttribute('data-theme', theme);
            }
        } catch (error) {
            // Theme restoration is optional; the preloader still renders.
        }
    })();
</script>
