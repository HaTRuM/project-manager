<?php

declare(strict_types=1);

namespace App\Modules\Issues\Enums;

enum IssuePriority: int
{
    case None = 0;
    case Urgent = 1;
    case High = 2;
    case Medium = 3;
    case Low = 4;

    public function label(): string
    {
        return match ($this) {
            self::None => 'Sin prioridad',
            self::Urgent => 'Urgente',
            self::High => 'Alta',
            self::Medium => 'Media',
            self::Low => 'Baja',
        };
    }
}
