<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
$views = ['history'=>'History', 'versions'=>'Versions', 'trash'=>'Trash', 'changes'=>'Recent changes', 'recent'=>'Recent files', 'bookmarks'=>'Bookmarks'];
$indexed = FileMagician\Storage\Database::open() !== null;
if ($indexed) {
    $views = ['activity'=>'Activity', 'errors'=>'Errors', 'security'=>'Sign-ins', 'sessions'=>'Sessions']
        + $views + ['storage'=>'Storage & account'];
}
