            </div>
            <footer class="login-footer">
                <span>&copy; <?= date('Y') ?> Guagua National Colleges, Inc.</span>
                <span class="login-footer-sep" aria-hidden="true">&middot;</span>
                <span>Authorized Personnel Only</span>
            </footer>
        </section>
    </main>
</div>
<script src="/assets/js/auth-password.js" defer></script>
<?php if (isset($authScript)): ?><script src="<?= $e($authScript) ?>" defer></script><?php endif; ?>
</body>
</html>
