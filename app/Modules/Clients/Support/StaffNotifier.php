<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Models\SupportWidget;
use App\Modules\Clients\Notifications\ClientCommentedNotification;
use App\Modules\Clients\Notifications\PackageDecidedNotification;
use App\Modules\Clients\Notifications\SupportTicketReceivedNotification;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Support\WorkspaceTelegram;
use App\Support\Telegram\TelegramBatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use NumberFormatter;

/**
 * Tells the team about what clients do in the portal, by mail and in the
 * workspace Telegram group when one is configured.
 */
final class StaffNotifier
{
    public function clientCommented(Comment $comment, Issue $issue, Client $client): void
    {
        $issue->loadMissing(['project' => fn ($q) => $q->withoutGlobalScopes(), 'team' => fn ($q) => $q->withoutGlobalScopes()]);

        $recipients = $this->staff(
            [$issue->assignee_user_id, $issue->project?->lead_user_id],
            (int) $issue->workspace_id,
        );
        $author = (string) $comment->user?->name;

        Notification::send($recipients, new ClientCommentedNotification(
            $issue->identifier(), $issue->title, $client->displayName(), $author, $comment->body,
        ));

        $this->telegram((int) $issue->workspace_id, '💬 <b>'.e($client->displayName()).'</b> comenta en '
            .e($issue->identifier()).' «'.e($issue->title).'»: '.e(Str::limit($comment->body, 280)));
    }

    public function packageDecided(OfferPackage $package, Offer $offer, Client $client): void
    {
        $accepted = $package->status === OfferPackage::ACCEPTED;
        $price = self::euros($package->price_cents);

        Notification::send(
            $this->staff([$offer->created_by_user_id], (int) $offer->workspace_id),
            new PackageDecidedNotification($accepted, $package->title, $offer->number, $offer->id, $client->displayName(), $price),
        );

        $icon = $accepted ? '✅' : '❌';
        $verb = $accepted ? 'acepta' : 'rechaza';
        $this->telegram((int) $offer->workspace_id, $icon.' <b>'.e($client->displayName()).'</b> '.$verb
            .' «'.e($package->title).'» ('.e($price).') de la oferta '.e($offer->number));
    }

    /**
     * New ticket from the support widget. Only the identifier and subject
     * leave the app: reporters may be patients, so no description, emails
     * or screenshots go to mail or Telegram.
     */
    public function ticketReceived(Issue $issue, SupportWidget $widget): void
    {
        $project = Project::query()->withoutGlobalScopes()->find($widget->project_id);

        Notification::send(
            $this->staff([$project?->lead_user_id], (int) $widget->workspace_id),
            new SupportTicketReceivedNotification($issue->identifier(), $issue->title, (string) $project?->name),
        );

        $this->telegram((int) $widget->workspace_id, '🎫 Nuevo ticket de soporte en <b>'.e((string) $project?->name)
            .'</b>: '.e($issue->identifier()).' «'.e(Str::limit($issue->title, 120)).'»');
    }

    /**
     * Staff users among the given ids that are still workspace members;
     * the workspace owner when nobody is left.
     *
     * @param  list<int|null>  $ids
     * @return Collection<int, User>
     */
    private function staff(array $ids, int $workspaceId): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => $v === null ? null : (int) $v, $ids))));
        $memberIds = WorkspaceMember::query()->where('workspace_id', $workspaceId)->whereIn('user_id', $ids)->pluck('user_id');

        $users = User::query()->whereIn('id', $memberIds)->whereNull('client_id')->get();
        if ($users->isEmpty()) {
            $ownerId = Workspace::query()->whereKey($workspaceId)->value('owner_user_id');
            $users = User::query()->whereKey($ownerId)->get();
        }

        return $users;
    }

    /** @param string $html Telegram HTML; user text must already be escaped. */
    private function telegram(int $workspaceId, string $html): void
    {
        $chatId = WorkspaceTelegram::resolveChatId($workspaceId);
        if ($chatId !== null) {
            app(TelegramBatcher::class)->enqueue($workspaceId, $chatId, $html, null);
        }
    }

    private static function euros(int $cents): string
    {
        return (new NumberFormatter('es_ES', NumberFormatter::CURRENCY))->formatCurrency($cents / 100, 'EUR');
    }
}
