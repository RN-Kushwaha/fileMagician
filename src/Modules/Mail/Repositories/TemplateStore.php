<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Repositories;

use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\Services\EmailTemplate;
use RuntimeException;

final class TemplateStore
{
    private readonly SiteDatabase $db;

    public function __construct(string $dir)
    {
        $this->db = SiteDatabase::open($dir);
    }

    public function list(?callable $preview = null): array
    {
        $items = [];
        foreach ($this->db->records('templates') as $item) {
            $summary = ['id'=>$item['id'], 'name'=>$item['template']['name'], 'version'=>$item['version']];
            if ($preview) $summary['preview'] = $preview($item['template']);
            $items[] = $summary;
        }
        usort($items, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return $items;
    }

    public function get(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Choose a saved template.', 400);
        return $this->db->transaction(function () use ($id) {
            $record = $this->db->get('templates', $id) ?? throw new RuntimeException('This template no longer exists.', 404);
            $record['versions'] = [];
            foreach ($this->db->run('SELECT version,saved,payload FROM template_versions WHERE template_id=? ORDER BY version', [$id]) as $row) {
                $record['versions'][$row['version']] = ['saved'=>$row['saved'], 'template'=>json_decode($row['payload'], true, 24, JSON_THROW_ON_ERROR)];
            }
            return $record;
        }, write:false);
    }

    public function delete(string $id, int $version): void
    {
        $this->db->transaction(function () use ($id, $version) {
            if ($this->get($id)['version'] !== $version) {
                throw new RuntimeException('This template changed. Refresh the library before deleting it.', 409);
            }
            if (!$this->db->remove('templates', $id)) throw new RuntimeException('Could not delete the template.', 503);
        });
    }

    public function save(string $id, int $version, array $template, ?int $restore = null): array
    {
        return $this->db->transaction(function () use ($id, $version, $template, $restore) {
            if ($id === '' && $this->db->count('templates') >= 40) {
                throw new RuntimeException('This site has reached its 40-template limit.', 409);
            }
            $current = $id === '' ? ['id'=>bin2hex(random_bytes(16)), 'version'=>0, 'versions'=>[]] : $this->get($id);
            if ($version !== $current['version']) throw new RuntimeException('This template changed in another tab. Reopen it before saving.', 409);
            if ($restore !== null) {
                $template = $current['versions'][$restore]['template'] ?? throw new RuntimeException('This version is no longer available.', 404);
            }
            $template = EmailTemplate::normalize($template);
            if ($current['version'] > 0 && $template === $current['template']) return $current;
            $current['template'] = $template;
            ++$current['version'];
            $current['versions'][$current['version']] = ['saved'=>time(), 'template'=>$template];
            $current['versions'] = array_slice($current['versions'], -12, null, true);
            $this->db->put('templates', $current['id'], array_diff_key($current, ['versions'=>true]));
            $this->db->run('INSERT INTO template_versions(template_id,version,saved,payload) VALUES (?,?,?,?)',
                [$current['id'], $current['version'], $current['versions'][$current['version']]['saved'], json_encode($template, JSON_THROW_ON_ERROR)]);
            $this->db->run('DELETE FROM template_versions WHERE template_id=? AND version<=?', [$current['id'], $current['version'] - 12]);
            return $current;
        });
    }
}
