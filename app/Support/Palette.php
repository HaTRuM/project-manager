<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Default colours of the AIMS identity (warm palette). Anything that needs a
 * fallback colour for a team, project, initiative or workflow state takes it
 * from here, so the palette lives in one place.
 */
final class Palette
{
    /** Default colour for teams, projects and initiatives (terracota). */
    public const ENTITY = '#c2552d';

    /** Default label colour (stone). */
    public const LABEL = '#8a837d';

    /** Default workflow-state colours by state type. */
    public const STATE_TRIAGE = '#e09a1a';

    public const STATE_BACKLOG = '#a8a29e';

    public const STATE_UNSTARTED = '#8a837d';

    public const STATE_STARTED = '#d97706';

    public const STATE_IN_REVIEW = '#2f7f8a';

    public const STATE_COMPLETED = '#3f8f5f';

    public const STATE_CANCELED = '#b0a59c';
}
