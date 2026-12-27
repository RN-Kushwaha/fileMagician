<?php
declare(strict_types=1);

namespace FileMagician\Modules\Notes\Repositories;

use FileMagician\Core\Storage\ProjectDocument;

final class ProjectNotes extends ProjectDocument
{
    protected const LABEL = 'Notes';
    protected const FILENAME = '/notes-%s.txt';
}
