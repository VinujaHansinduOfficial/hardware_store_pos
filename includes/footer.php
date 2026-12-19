    </div><!-- /.app-container -->
</main>

<footer class="site-footer">
    <div class="site-footer__inner">
        <div class="site-footer__brand">
            <?= e(APP_NAME) ?>
            <span>&copy; <?= date('Y') ?> &middot; Hardware Store POS System</span>
        </div>
        <div class="site-footer__credit">
            Developed by <strong>NEXHUS CODE HUB</strong> &copy; All Rights Reserved
        </div>
    </div>
</footer>

<script>window.HWPOS_BASE_URL = <?= json_encode(BASE_URL) ?>;</script>
<script src="<?= BASE_URL ?>/assets/js/app.js?v=2"></script>
<script src="<?= BASE_URL ?>/assets/js/offline-sync.js"></script>
<script src="<?= BASE_URL ?>/assets/js/ajax.js"></script>
<script src="<?= BASE_URL ?>/assets/js/pos.js"></script>
</body>
</html>
