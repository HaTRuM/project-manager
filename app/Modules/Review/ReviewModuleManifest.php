<?php

declare(strict_types=1);

namespace App\Modules\Review;

use App\Core\Contracts\ModuleManifest;
use App\Core\Contracts\ProvidesMcpTools;
use App\Modules\Review\Mcp\Tools\DecisionsRecord;
use App\Modules\Review\Mcp\Tools\IdeasDecide;
use App\Modules\Review\Mcp\Tools\IdeasList;
use App\Modules\Review\Mcp\Tools\IdeasPropose;
use App\Modules\Review\Mcp\Tools\IssuesSubmit;
use App\Modules\Review\Mcp\Tools\MetricsGet;
use App\Modules\Review\Mcp\Tools\QuestionsAnswer;
use App\Modules\Review\Mcp\Tools\QuestionsList;
use App\Modules\Review\Mcp\Tools\ReviewsDecide;
use App\Modules\Review\Mcp\Tools\ReviewsList;
use App\Modules\Review\Mcp\Tools\VariantsCreate;

final class ReviewModuleManifest implements ModuleManifest, ProvidesMcpTools
{
    public function slug(): string
    {
        return 'review';
    }

    public function label(): string
    {
        return 'Revisión';
    }

    public function description(): string
    {
        return 'Directing intent and checking quality: acceptance criteria, deliveries with evidence (mockups, videos), human review, variants and decisions, and quality metrics.';
    }

    public function icon(): string
    {
        return 'check';
    }

    public function isMandatory(): bool
    {
        return true;
    }

    public function defaultLimits(): array
    {
        return [];
    }

    public function onboardingSteps(): array
    {
        return [];
    }

    public function dependencies(): array
    {
        return ['workspaces', 'issues', 'agents'];
    }

    public function mcpTools(): array
    {
        return [
            IssuesSubmit::class,
            ReviewsList::class,
            ReviewsDecide::class,
            VariantsCreate::class,
            DecisionsRecord::class,
            MetricsGet::class,
            QuestionsList::class,
            QuestionsAnswer::class,
            IdeasPropose::class,
            IdeasList::class,
            IdeasDecide::class,
        ];
    }
}
