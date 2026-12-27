<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Repositories;

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\Services\EmailTemplate;
use RuntimeException;

final class TemplateStore
{
    public function __construct(private readonly string $dir) {}

    private function path(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Choose a saved template.', 400);
        return $this->dir . '/email-template-' . $id . '.state';
    }

    public function list(): array
    {
        $items = [];
        foreach (glob($this->dir . '/email-template-*.state') ?: [] as $file) {
            $item = FormStorage::read($file);
            if ($item) $items[] = ['id'=>$item['id'], 'name'=>$item['template']['name'], 'version'=>$item['version']];
        }
        usort($items, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return $items;
    }

    public function get(string $id): array
    {
        return FormStorage::read($this->path($id)) ?? throw new RuntimeException('This template no longer exists.', 404);
    }

    public function save(string $id, int $version, array $template, ?int $restore = null): array
    {
        return FormStorage::locked($this->dir, 'templates.lock', function () use ($id, $version, $template, $restore) {
            if ($id === '' && count(glob($this->dir . '/email-template-*.state') ?: []) >= 40) {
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
            FormStorage::save($this->path($current['id']), $current);
            return $current;
        });
    }
}
