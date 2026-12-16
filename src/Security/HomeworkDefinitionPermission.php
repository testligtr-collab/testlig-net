<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Draft homework authorization attributes for HomeworkDefinitionVoter.
 * VIEW/EDIT/ASSIGN target a HomeworkDefinition; CREATE targets the Classroom.
 * PANEL is subject-less access for list/create only (membership or ROLE_TEACHER); object routes stay opaque 404.
 */
final class HomeworkDefinitionPermission
{
    public const VIEW = 'HOMEWORK_DEFINITION_VIEW';
    public const EDIT = 'HOMEWORK_DEFINITION_EDIT';
    public const CREATE = 'HOMEWORK_DEFINITION_CREATE';
    public const ASSIGN = 'HOMEWORK_DEFINITION_ASSIGN';
    public const PANEL = 'HOMEWORK_DEFINITION_PANEL';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::VIEW, self::EDIT, self::CREATE, self::ASSIGN, self::PANEL];
    }
}
