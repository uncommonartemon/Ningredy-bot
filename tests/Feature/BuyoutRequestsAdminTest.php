<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageBuyerNotes;
use App\Ai\Tools\ManageBuyoutSite;
use App\Filament\Pages\BuyoutSettingsPage;
use App\Filament\Resources\BuyoutRequests\BuyoutRequestResource;
use App\Filament\Resources\BuyoutRequests\Pages\ListBuyoutRequests;
use App\Filament\Resources\BuyoutRequests\Pages\ViewBuyoutRequest;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Models\BuyoutRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Buyout\BuyoutPhotos;
use App\Services\Buyout\BuyoutSite;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Tests\TestCase;

/** The shop's side of the buyout page (decision of 2026-12-23): the list, the answers, the pictures, the settings and the chat. */
class BuyoutRequestsAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.name' => 'admin']);
        $this->actingAs(User::factory()->create(['name' => 'admin', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');
    }

    public function test_the_list_opens_on_the_new_ones_and_its_tab_says_how_many_wait(): void
    {
        $this->assertNull(BuyoutRequestResource::getNavigationBadge());
        $new = $this->request();
        $offered = $this->request(['status' => BuyoutRequest::OFFERED]);

        $this->assertSame('1', BuyoutRequestResource::getNavigationBadge());
        $list = Livewire::test(ListBuyoutRequests::class)->assertCanSeeTableRecords([$new])->assertCanNotSeeTableRecords([$offered]);
        $this->assertSame(['new' => '1', 'offered' => '1', 'agreed' => '0', 'arrived' => '0', 'bought' => '0', 'declined' => '0', 'withdrawn' => '0', 'all' => '2'],
            array_map(fn ($tab): string => (string) $tab->getBadge(), $list->instance()->getCachedTabs()));
        $list->set('activeTab', 'all')->assertCanSeeTableRecords([$new, $offered])
            ->searchTable('V-000002')->assertCanSeeTableRecords([$offered])->assertCanNotSeeTableRecords([$new]);
    }

    /** The search above every page reads a unit's number and a request's number, and takes neither for the other. */
    public function test_a_request_and_a_unit_are_each_found_by_their_own_number(): void
    {
        $request = $this->request(['phone' => '+420 777 000 111']);
        $request->forceFill(['number' => 'V-000642'])->saveQuietly();
        $product = Product::create(['category_id' => Category::query()->where('slug', 'ssd')->firstOrFail()->id, 'title' => 'Kingston NV2',
            'product_type' => 'component', 'status' => 'published', 'is_active' => true]);
        $variant = $product->variants()->create(['sku' => 'NV2', 'condition' => 'new', 'price' => 900, 'currency' => 'CZK', 'is_default' => true, 'is_active' => true]);
        $unit = StockUnit::create(['product_variant_id' => $variant->id, 'product_title' => $product->title, 'status' => StockUnit::IN_STOCK]);
        $unit->forceFill(['code' => 'U-000642'])->saveQuietly();
        $found = fn (string $typed): array => [
            StockUnitResource::getGlobalSearchResults($typed)->map(fn (GlobalSearchResult $result): string => (string) $result->title)->all(),
            BuyoutRequestResource::getGlobalSearchResults($typed)->map(fn (GlobalSearchResult $result): string => (string) $result->title)->all(),
        ];

        $this->assertSame([[], ['V-000642']], $found('V-000642'));
        foreach (['U-000642', 'u642'] as $typed) {
            $this->assertSame([['U-000642'], []], $found($typed), $typed);
        }
        // Bare digits are both, each in its own group; so is the mark, which names one row of each kind (decision of 2026-12-30).
        foreach (['642', '#642', '№642'] as $typed) {
            $this->assertSame([['U-000642'], ['V-000642']], $found($typed), $typed);
        }
    }

    public function test_a_price_is_named_and_the_request_becomes_an_offer(): void
    {
        $request = $this->request();

        Livewire::test(ListBuyoutRequests::class)
            ->callAction(TestAction::make('offer')->table($request), ['offer_price' => 3500, 'note' => 'Без зарядки'])->assertHasNoActionErrors();
        $this->assertSame([BuyoutRequest::OFFERED, 3500.0, 'Без зарядки'], [$request->refresh()->status, $request->offer_price, $request->note]);

        Livewire::test(ViewBuyoutRequest::class, ['record' => $request->id])->callAction('offer', ['offer_price' => null])->assertHasActionErrors(['offer_price']);
    }

    public function test_the_price_goes_with_a_message_and_its_day_and_the_link_is_there_to_send(): void
    {
        BuyoutSite::save(['offer_days' => 14]);
        $request = $this->request(['lang' => 'uk']);
        $page = fn () => Livewire::test(ViewBuyoutRequest::class, ['record' => $request->id]);
        $page()->assertSee('https://buyout.test/uk/nabidka/'.$request->link_key);

        $offer = ['offer_price' => 3500, 'seller_message' => 'Bez nabíječky', 'note' => 'nejvýš 4000'];
        $page()->callAction('offer', $offer)->assertHasNoActionErrors();
        $this->assertSame(['Bez nabíječky', now()->format('Y-m-d')], [$request->refresh()->seller_message, $request->offered_at->format('Y-m-d')]);
        $page()->assertSee('Действует до '.now()->addDays(14)->format('d.m.Y'));

        // The same price again, when it has run out: the term begins anew.
        $this->travel(20)->days();
        $page()->assertSee('Срок цены вышел')->callAction('offer', $offer)->assertHasNoActionErrors();
        $this->assertSame(now()->format('Y-m-d'), $request->refresh()->offered_at->format('Y-m-d'));

        config(['buyout.host' => '']);
        $page()->assertDontSee($request->link_key)->assertSee('Появится, когда у страницы выкупа будет домен');
    }

    public function test_the_buttons_follow_the_stages(): void
    {
        foreach ([
            [['status' => BuyoutRequest::NEW], ['offer', 'bought', 'decline']],
            [['status' => BuyoutRequest::OFFERED], ['offer', 'arrived', 'bought', 'decline', 'backToNew']],
            [['status' => BuyoutRequest::OFFERED, 'arrived_at' => now()], ['offer', 'bought', 'decline', 'backToNew']],
            [['status' => BuyoutRequest::AGREED], ['offer', 'arrived', 'bought', 'decline', 'backToNew']],
            [['status' => BuyoutRequest::ARRIVED], ['offer', 'bought', 'decline', 'backToNew']],
            [['status' => BuyoutRequest::BOUGHT], ['backToNew']],
            [['status' => BuyoutRequest::DECLINED], ['offer', 'bought', 'backToNew']],
            [['status' => BuyoutRequest::WITHDRAWN], ['offer', 'bought', 'backToNew']],
        ] as [$change, $shown]) {
            $page = Livewire::test(ViewBuyoutRequest::class, ['record' => $this->request($change)->id]);
            foreach (['offer', 'arrived', 'bought', 'decline', 'backToNew'] as $button) {
                in_array($button, $shown, true) ? $page->assertActionVisible($button) : $page->assertActionHidden($button);
            }
        }
        $request = $this->request(['status' => BuyoutRequest::AGREED]);
        Livewire::test(ViewBuyoutRequest::class, ['record' => $request->id])->callAction('arrived');
        $this->assertSame(BuyoutRequest::ARRIVED, $request->refresh()->status);
        $this->assertNotNull($request->arrived_at);
        Livewire::test(ListBuyoutRequests::class)->set('activeTab', 'arrived')->assertCanSeeTableRecords([$request]);
    }

    /** The window was opened before the seller answered: what it would write is not laid over the answer. */
    public function test_a_seller_s_answer_is_not_written_over_by_an_open_window(): void
    {
        $request = $this->request(['status' => BuyoutRequest::OFFERED, 'offer_price' => 3500]);
        foreach (['offer' => ['offer_price' => 3000], 'decline' => ['note' => 'Старый']] as $button => $typed) {
            $request->update(['status' => BuyoutRequest::OFFERED]);
            $window = Livewire::test(ViewBuyoutRequest::class, ['record' => $request->id])->mountAction($button);
            $request->update(['status' => BuyoutRequest::AGREED, 'seller_answer' => BuyoutRequest::SAID_YES]);
            $window->setActionData($typed)->callMountedAction()->assertNotified('Не записано: заявка изменилась');
            $this->assertSame([BuyoutRequest::AGREED, 3500.0, null], [$request->refresh()->status, $request->offer_price, $request->note]);
        }
    }

    public function test_the_admin_sees_what_the_seller_answered_as_text(): void
    {
        $request = $this->request(['status' => BuyoutRequest::WITHDRAWN, 'seller_answer' => BuyoutRequest::SAID_NO, 'seller_reason' => 'Málo <b>peněz</b>
zkuste víc']);
        Livewire::test(ViewBuyoutRequest::class, ['record' => $request->id])->assertSee('Отказался от цены')->assertSee('Málo &lt;b&gt;peněz', false)->assertDontSee('<b>peněz', false);
    }

    public function test_a_request_is_bought_declined_with_a_reason_and_taken_back(): void
    {
        $request = $this->request(['note' => 'Звонили']);
        $page = fn () => Livewire::test(ViewBuyoutRequest::class, ['record' => $request->id]);

        $page()->assertActionHidden('backToNew')->callAction('decline', ['note' => ''])->assertHasActionErrors(['note']);
        // The window opens with the note as it is: a reason is added to it, not written over it.
        $page()->mountAction('decline')->assertActionDataSet(['note' => 'Звонили']);
        $page()->callAction('decline', ['note' => 'Звонили. Слишком старый'])->assertHasNoActionErrors();
        $this->assertSame([BuyoutRequest::DECLINED, 'Звонили. Слишком старый'], [$request->refresh()->status, $request->note]);

        $page()->assertActionHidden('decline')->callAction('backToNew');
        $this->assertSame(BuyoutRequest::NEW, $request->refresh()->status);

        $page()->callAction('bought');
        $this->assertSame(BuyoutRequest::BOUGHT, $request->refresh()->status);
        $page()->assertActionHidden('bought')->assertActionHidden('offer')->assertActionHidden('decline')->assertActionVisible('backToNew');
    }

    public function test_the_page_of_a_request_shows_the_person_as_links_and_the_pictures(): void
    {
        $request = $this->request(['phone' => '+420 777 000 111', 'photos' => [$this->picture()]]);

        $this->get(BuyoutRequestResource::getUrl('view', ['record' => $request]))->assertOk()
            ->assertSee('href="tel:+420777000111"', false)->assertSee('href="mailto:eva@example.com"', false)
            ->assertSee('/admin/buyout-requests/'.$request->id.'/photos/0"', false)->assertSee('V-000001');

        // The form takes such an address, and its fields must not reach the letter.
        $request->update(['email' => 'victim?bcc=evil%40evil.test&body=hello@x.test']);
        $this->get(BuyoutRequestResource::getUrl('view', ['record' => $request]))->assertOk()
            ->assertSee('href="mailto:victim%3Fbcc%3Devil%2540evil.test%26body%3Dhello@x.test"', false)->assertDontSee('mailto:victim?', false);
    }

    public function test_the_list_and_the_page_show_what_was_said_further(): void
    {
        $request = $this->request(['quantity' => 12, 'reply' => 'call', 'phone' => '+420 777 000 111', 'city' => 'Brno',
            'details' => ['age' => '3_5', 'extras' => ['charger', 'box'], 'accounts' => 'no', 'specs' => 'Core i5, 16 GB']]);

        Livewire::test(ListBuyoutRequests::class)->assertSee('Ноутбук · 12 шт. · 3–5 лет · Зарядка, Коробка')->assertSee('Ещё не вышел')->assertSee('Brno · Позвонить');
        $page = Livewire::test(ViewBuyoutRequest::class, ['record' => $request->id]);
        foreach (['12 шт.', '3–5 лет', 'Зарядка, Коробка', 'Ещё не вышел', 'Core i5, 16 GB', 'Позвонить'] as $said) {
            $page->assertSee($said);
        }
        // A request that says none of it, as every one before these fields.
        $plain = $this->request();
        Livewire::test(ViewBuyoutRequest::class, ['record' => $plain->id])->assertSee('1 шт.')->assertSee('не указано');
        Livewire::test(ListBuyoutRequests::class)->assertCanSeeTableRecords([$plain]);
    }

    public function test_the_pictures_are_given_to_a_signed_in_admin_only(): void
    {
        $request = $this->request(['photos' => [$this->picture()]]);
        $address = '/admin/buyout-requests/'.$request->id.'/photos/0';

        $this->get($address)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/admin/buyout-requests/'.$request->id.'/photos/1')->assertNotFound();
        $this->get('/admin/buyout-requests/99/photos/0')->assertNotFound();
        // A number longer than an integer of PHP is an unknown one, not a failure.
        $this->get('/admin/buyout-requests/'.$request->id.'/photos/99999999999999999999')->assertNotFound();
        $this->get('/admin/buyout-requests/99999999999999999999/photos/0')->assertNotFound();

        auth()->logout();
        $this->app->forgetScopedInstances();
        $this->get($address)->assertRedirect('/admin/login');
        $this->get('/admin/buyout-preview')->assertRedirect('/admin/login');
        $this->get('/admin/buyout-preview/cs/monitors')->assertRedirect('/admin/login');
        // A signed-in account that is not the admin's is refused as well.
        $this->actingAs(User::factory()->create(['name' => 'somebody', 'is_admin' => false]));
        $this->get($address)->assertForbidden();
    }

    public function test_a_deleted_request_takes_its_pictures_along(): void
    {
        $request = $this->request(['photos' => [$this->picture(), $this->picture()]]);
        $other = $this->request(['photos' => [$kept = $this->picture()]]);

        Livewire::test(ListBuyoutRequests::class)->callAction(TestAction::make(DeleteAction::class)->table($request));

        $this->assertModelMissing($request);
        $this->assertModelExists($other);
        $this->assertSame([$kept], Storage::disk(BuyoutPhotos::DISK)->allFiles());
    }

    public function test_what_came_to_nothing_is_deleted_after_twelve_months_without_a_change(): void
    {
        $old = [];
        foreach (BuyoutRequest::STATUSES as $status) {
            $old[$status] = $this->request(['status' => $status, 'photos' => [$this->picture()]]);
        }
        // Another price, or a refusal, after the thing came: it is still with the shop.
        $here = $this->request(['status' => BuyoutRequest::DECLINED, 'arrived_at' => now()]);
        $touched = $this->request();
        $this->travel(11)->months();
        $touched->update(['note' => 'Пишет ещё раз']);
        $this->artisan('model:prune', ['--model' => [BuyoutRequest::class]])->assertSuccessful();
        $this->assertSame(count(BuyoutRequest::STATUSES) + 2, BuyoutRequest::query()->count());

        $this->travel(32)->days();
        $this->artisan('model:prune', ['--model' => [BuyoutRequest::class]])->assertSuccessful();

        // A purchase stays: it belongs to the shop's papers. A thing that is with the shop is never forgotten by age.
        $this->assertEqualsCanonicalizing([$old[BuyoutRequest::BOUGHT]->id, $old[BuyoutRequest::ARRIVED]->id, $here->id, $touched->id], BuyoutRequest::query()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([...$old[BuyoutRequest::BOUGHT]->photoNames(), ...$old[BuyoutRequest::ARRIVED]->photoNames()], Storage::disk(BuyoutPhotos::DISK)->allFiles());
        $this->assertCount(1, array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'BuyoutRequest')
            && $event->expression === '0 0 * * *'));
    }

    public function test_the_preview_shows_the_page_and_its_form_that_sends_nothing(): void
    {
        foreach (['', '/cs', '/uk', '/en'] as $lang) {
            $page = $this->get('/admin/buyout-preview'.$lang)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertSee('data-preview', false)->assertSee('noindex')->getContent();
            $this->assertSame(1, preg_match('/<form\b([^>]*)>/', $page, $form));
            $this->assertDoesNotMatchRegularExpression('/action=|method=/', $form[1]);
            $this->assertMatchesRegularExpression('/<button type="submit"\s+disabled/', $page);
            $this->assertStringContainsString('/admin/buyout-preview/uk', $page);
        }
        $this->get('/admin/buyout-preview/en')->assertSee(trans('buyout.hero.title', [], 'en'));
        $this->post('/admin/buyout-preview')->assertStatus(405);
        // A page of one kind is seen before it is public, and its links stay in the preview.
        $page = $this->get('/admin/buyout-preview/uk/monitors')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('data-preview', false)->assertSee(trans('buyout.pages.monitors.h1', [], 'uk'))->assertDontSee('rel="canonical"', false)->getContent();
        $this->assertSame(1, preg_match('/<form\b([^>]*)>/', $page, $form));
        $this->assertDoesNotMatchRegularExpression('/action=|method=/', $form[1]);
        $this->assertStringContainsString('/admin/buyout-preview/en/monitors', $page);
        $this->assertStringContainsString('/admin/buyout-preview/uk/computers', $page);
        $this->assertStringNotContainsString('href="/uk/', $page);
        $this->get('/admin/buyout-preview/cs/nothing')->assertNotFound();
        // It is there before the domain is.
        config(['buyout.host' => '']);
        $this->get('/admin/buyout-preview')->assertOk()->assertDontSee('rel="canonical"', false);
    }

    public function test_the_settings_open_the_form_and_name_the_domain(): void
    {
        $page = Livewire::test(BuyoutSettingsPage::class)->assertSee('buyout.test')->assertSee('Закрыта: заполните');
        $page->fillForm(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com', 'visits' => 'Testovací 1, Praha'])->call('save')->assertHasNoFormErrors()
            ->assertSee('Открыта');
        $this->assertTrue(BuyoutSite::forPage()['open']);

        // A wrong value saves nothing, and the page says which.
        $page->fillForm(['legal_name' => 'Jiný', 'email' => 'not a mail'])->call('save')->assertNotified('Не сохранено');
        $this->assertSame('Jan Test', BuyoutSite::get()['legal_name']);

        config(['buyout.host' => '']);
        Livewire::test(BuyoutSettingsPage::class)->assertSee('BUYOUT_HOST');
    }

    public function test_the_terms_are_set_on_the_page_of_settings_and_a_wrong_one_saves_nothing(): void
    {
        $page = Livewire::test(BuyoutSettingsPage::class)->assertSee('Куда слать посылки')->fillForm(['legal_name' => 'Jan Test', 'email' => 'vykup@example.com', 'reply_hours' => 24, 'offer_days' => 14,
            'postage' => 'refund', 'return_cost' => 'shop', 'payout' => ['transfer'], 'payout_days' => 3, 'kinds_off' => ['monitor'], 'whatsapp' => '+420 777 000 111', 'telegram' => '@vykup_test',
            'examples' => [['model' => 'Dell 5420', 'price' => 5400]]])->call('save')->assertHasNoFormErrors()->assertNotified('Настройки сохранены');
        $site = BuyoutSite::get();
        $this->assertSame([24, 14, 'refund', 'shop', ['transfer'], 3, ['monitor'], '+420 777 000 111', 'vykup_test', [['model' => 'Dell 5420', 'price' => 5400]]],
            [$site['reply_hours'], $site['offer_days'], $site['postage'], $site['return_cost'], $site['payout'], $site['payout_days'], $site['kinds_off'], $site['whatsapp'], $site['telegram'], $site['examples']]);

        $page->fillForm(['reply_hours' => 500])->call('save')->assertHasFormErrors(['reply_hours']);
        $page->fillForm(['reply_hours' => 48, 'whatsapp' => '777 000 111'])->call('save')->assertNotified('Не сохранено');
        $this->assertSame($site, BuyoutSite::get());

        $page->fillForm(['whatsapp' => '', 'reply_hours' => null, 'postage' => null, 'payout' => [], 'examples' => []])->call('save')->assertHasNoFormErrors();
        $this->assertSame([null, null, null, [], []], array_values(array_intersect_key(BuyoutSite::get(), array_flip(['whatsapp', 'reply_hours', 'postage', 'payout', 'examples']))));
    }

    public function test_the_chat_reads_requests_answers_them_and_deletes_them_after_a_confirmation(): void
    {
        $request = $this->request(['photos' => [$this->picture()], 'quantity' => 3, 'reply' => 'email', 'details' => ['age' => '1_3', 'accounts' => 'yes']]);
        $operator = app(DatabaseOperatorService::class);
        $where = ['filters' => [['column' => 'number', 'operator' => '=', 'value' => 'V-000001']]];

        $row = $operator->query('buyout_requests', $where)['rows'][0];
        $this->assertSame('Lenovo ThinkPad T14', $row['model']);
        $this->assertSame([3, 'email', ['age' => '1_3', 'accounts' => 'yes']], [$row['quantity'], $row['reply'], $row['details']]);
        // What the chat reads goes to the AI provider: who offers it is opened in the admin only.
        $this->assertSame([], array_intersect(['name', 'phone', 'email', 'photos', 'link_key', 'link_hash', 'seller_reason'], array_keys($row)));
        $request->update(['seller_reason' => 'Eva chce víc']);
        $everything = (string) json_encode([$operator->query('buyout_requests', []), $operator->prepare([['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['note' => 'x']]])], JSON_UNESCAPED_UNICODE);
        foreach (['eva@example.com', $request->link_key, $request->link_hash, 'Eva chce víc'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }

        // A price named for a new request is an offer, also when the chat forgets the status.
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['offer_price' => 4000]]]));
        $this->assertSame([BuyoutRequest::OFFERED, 4000.0], [$request->refresh()->status, $request->offer_price]);
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['status' => 'declined', 'note' => 'Старый']]]));
        $this->assertSame([BuyoutRequest::DECLINED, 'Старый'], [$request->refresh()->status, $request->note]);

        // The message to the seller and the later steps are written where the old ones are.
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['offer_price' => 4500, 'status' => 'offered', 'seller_message' => 'S nabíječkou']]]));
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['status' => 'arrived']]]));
        $this->assertSame([BuyoutRequest::ARRIVED, 'S nabíječkou'], [$request->refresh()->status, $request->seller_message]);
        $this->assertNotNull($request->arrived_at);

        foreach ([['action' => 'create', 'table' => 'buyout_requests', 'values' => ['status' => 'new']],
            ['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['link_key' => 'x']],
            ['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['seller_answer' => 'agreed']],
            ['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['offered_at' => '2100-01-01']],
            ['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['email' => 'other@example.com']],
            ['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['status' => 'lost']],
            ['action' => 'update', 'table' => 'buyout_requests', 'selection' => $where, 'values' => ['quantity' => 5]]] as $refused) {
            try {
                $operator->prepare([$refused]);
                $this->fail('Taken: '.json_encode($refused));
            } catch (ValidationException) {
                $this->assertSame('eva@example.com', $request->refresh()->email);
            }
        }

        $plan = $operator->prepare([['action' => 'delete', 'table' => 'buyout_requests', 'selection' => $where]]);
        $this->assertTrue($plan['requires_confirmation']);
        $operator->execute($plan);
        $this->assertModelMissing($request);
    }

    public function test_the_chat_knows_what_a_request_is_and_changes_the_page_s_settings(): void
    {
        $update = TelegramUpdate::create(['update_id' => 1, 'telegram_user_id' => '1', 'chat_id' => '1', 'text' => 'выкуп', 'payload' => [], 'status' => 'processing']);
        $agent = new ServerAssistantAgent($update);
        foreach (['buyout_requests', 'ManageBuyoutSite', '`quantity`', '`details`', '`reply`', 'seller_message', 'offered_at', ...BuyoutRequest::STATUSES] as $word) {
            $this->assertStringContainsString($word, (string) $agent->instructions());
        }
        // What the shop sells and what it buys are told apart by one instruction: neither side's words are lost beside the other's.
        foreach (['V-000012', 'U-000642', 'show_sold_out', 'left_site', 'back_on_site', 'ManageBuyerNotes'] as $word) {
            $this->assertStringContainsString($word, (string) $agent->instructions());
        }
        $this->assertContains(ManageBuyerNotes::class, collect($agent->tools())->map(fn (object $tool): string => $tool::class)->all());
        $this->assertContains(ManageBuyoutSite::class, collect($agent->tools())->map(fn (object $tool): string => $tool::class)->all());

        $answer = json_decode((string) (new ManageBuyoutSite($update))->handle(new Request(['action' => 'set',
            'fields' => ['legal_name' => 'Jan Test', 'phone' => '+420 777 000 111']])), true);
        $this->assertTrue($answer['ok']);
        $this->assertTrue($answer['form_open'] ?? $answer['result']['form_open'] ?? false);
        $this->assertSame('Jan Test', BuyoutSite::get()['legal_name']);
    }

    public function test_the_chat_sets_a_term_and_takes_it_back(): void
    {
        $ask = function (int $message, array $fields): array {
            $update = TelegramUpdate::create(['update_id' => $message, 'telegram_user_id' => '1', 'chat_id' => '1', 'text' => 'условия', 'payload' => [], 'status' => 'processing']);

            return json_decode((string) (new ManageBuyoutSite($update))->handle(new Request(['action' => 'set', 'fields' => $fields])), true);
        };
        $this->assertTrue($ask(1, ['parcels' => 'Balíková 3, Brno', 'reply_hours' => 24, 'postage' => 'shop', 'payout' => ['transfer'], 'examples' => [['model' => 'Dell 5420', 'price' => 5400]]])['ok']);
        $this->assertSame([24, 'shop', ['transfer']], [BuyoutSite::get()['reply_hours'], BuyoutSite::get()['postage'], BuyoutSite::get()['payout']]);

        $this->assertSame('Balíková 3, Brno', BuyoutSite::get()['parcels']);

        $this->assertFalse($ask(2, ['reply_hours' => 48, 'offer_days' => 500])['ok']);
        $this->assertSame(24, BuyoutSite::get()['reply_hours']);

        // A number and a choice have no empty value in the tool's schema.
        $this->assertTrue($ask(3, ['reply_hours' => 0, 'postage' => 'none', 'payout' => [], 'examples' => []])['ok']);
        $this->assertSame([null, null, [], []], [BuyoutSite::get()['reply_hours'], BuyoutSite::get()['postage'], BuyoutSite::get()['payout'], BuyoutSite::get()['examples']]);
    }

    /** @param  array<string, mixed>  $change */
    private function request(array $change = []): BuyoutRequest
    {
        return BuyoutRequest::query()->create([...['kind' => 'notebook', 'model' => 'Lenovo ThinkPad T14', 'condition' => 'defects', 'price' => 5000,
            'handover' => 'post', 'name' => 'Eva Zkouška', 'email' => 'eva@example.com'], ...$change]);
    }

    private function picture(): string
    {
        Storage::disk(BuyoutPhotos::DISK)->put($name = fake()->unique()->lexify('????????????').'.jpg', 'jpeg');

        return $name;
    }
}
