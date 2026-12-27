<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderAuthFooter(): void
{
    ?>
<footer class="loginFooter"><a href="https://github.com/RN-Kushwaha/fileMagician" target="_blank" rel="noopener noreferrer"><i data-auth-icon="github"></i> fileMagician on GitHub</a></footer>
    <?php
}
