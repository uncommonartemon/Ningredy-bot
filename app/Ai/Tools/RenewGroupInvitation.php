<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Exceptions\RefusedInTheChat;
use App\Models\CustomerGroup;
use App\Models\TelegramUpdate;
use App\Services\Telegram\TelegramDatabaseOperator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * A new sign-up link of a customers' group in place of the one that went to the wrong person, from the chat (decision of
 * 2026-12-22): what «Новая ссылка» does on the group's page in the admin. The code of a link is made by the shop, never
 * written, so the database tool refuses it and names this one.
 */
class RenewGroupInvitation implements Tool
{
    use RecordsOperations;

    /** The groups an answer lists when the one named was not found. */
    private const int LISTED = 30;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'A new sign-up link for a group of customers in place of its old one («сделай новую ссылку для оптовиков», «ссылка ушла не тому»). `group` is the '
            .'group\'s name or id. The old link opens nothing from that moment; the customers who signed up stay in the group. Give `url` exactly as it is '
            .'returned and say that the old link no longer works. `closed_by` means the new one lets nobody in either: say which switch of customer_groups is '
            .'off. With `problems` nothing was changed: `groups` are the ones there are, ask which is meant.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            app(TelegramDatabaseOperator::class)->assertAuthorized($this->update);
            $group = self::group($request->string('group')->trim()->toString());

            // Keyed by the message and the group: the same words handled twice do not kill the link they have just given.
            return $this->json($this->recordOperation($this->update, class_basename(self::class), 'renew_group_invitation', [], function () use ($group): array {
                $group->renewInvitation();
                $closed = array_keys(array_filter(['is_active' => ! $group->is_active, 'registration_open' => ! $group->registration_open]));

                return ['group' => ['id' => (int) $group->id, 'name' => $group->name], 'url' => $group->inviteUrl(), 'old_link_works' => false,
                    'customers' => $group->customers()->count(), ...($closed === [] ? [] : ['closed_by' => $closed])];
            }, CustomerGroup::class, (int) $group->id));
        } catch (RefusedInTheChat $refused) {
            return $this->json(['ok' => false, 'written' => false, 'problems' => $refused->problems]);
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'written' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    /** The one group of this name, or with this id when no group is called so; anything else is asked about. */
    private static function group(string $named): CustomerGroup
    {
        $groups = CustomerGroup::query()->withCount('customers')->orderBy('sort_order')->orderBy('id')->get();
        $found = $groups->filter(fn (CustomerGroup $group): bool => mb_strtolower($group->name) === mb_strtolower($named));
        if ($found->isEmpty() && preg_match('/^#?(\d+)$/', $named, $id) === 1) {
            $found = $groups->where('id', (int) $id[1]);
        }
        if ($found->count() === 1) {
            return $found->first();
        }
        $possible = $found->isEmpty() ? $groups : $found;

        throw RefusedInTheChat::because($found->isEmpty() ? 'group_not_found' : 'several_groups',
            $possible->isEmpty() ? 'The shop has no groups of customers yet.' : 'Ask which of these groups is meant, then name it by its id.',
            ['group' => $named, 'groups' => $possible->take(self::LISTED)->map(fn (CustomerGroup $group): array => [
                'id' => (int) $group->id, 'name' => $group->name, 'customers' => (int) $group->customers_count, 'note' => $group->note])->values()->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['group' => $schema->string()->max(255)->description('The group\'s name as the person said it, or its id.')->required()];
    }
}
