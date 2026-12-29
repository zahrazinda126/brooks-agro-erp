<?php

namespace Tests\Feature;

use App\Models\{AnimalGroup, Communication, Department, EggCollection, ExecutiveDirective, FeedConsumption, Module, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ClearMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, bool $superuser = false): User
    {
        $role = Role::firstOrCreate(['code' => $role], ['name' => $role, 'rank' => 10, 'is_active' => true]);
        $role->forceFill(['is_superuser' => $superuser])->save();

        return User::create(['username' => 'user-'.$role->code, 'name' => 'User '.$role->code, 'password' => 'secret-pass', 'role_id' => $role->id, 'is_active' => true, 'must_change_password' => false]);
    }

    public function test_the_pa_can_forward_a_directive_and_the_ceo_is_told(): void
    {
        [$pa, $ceo, $director, $worker] = [$this->user(User::PA_ROLES[0]), $this->user('ceo'), $this->user('director'), $this->user('worker')];
        $directive = ExecutiveDirective::create(['title' => 'Fix fence', 'directive' => 'Repair it', 'responsible_team' => 'Farm', 'issued_on' => today(), 'status' => 'awaiting_forwarding', 'progress' => 0, 'directed_by' => $director->id, 'tracked_by' => $pa->id]);

        $this->actingAs($pa)->post(route('directives.forward', $directive), ['recipient' => 'user:'.$worker->id, 'responsible_team' => 'Farm', 'scheduled_for' => now()->addDay()->toDateTimeString()])
            ->assertRedirect()->assertSessionHasNoErrors();
        foreach ([$ceo, $director, $worker] as $person) $this->assertSame(1, Communication::where('recipient_id', $person->id)->where('created_by', $pa->id)->count());
    }

    public function test_a_worker_is_told_when_a_record_is_returned(): void
    {
        [$worker, $sales, $production] = [$this->user('worker'), $this->user('sales-manager'), $this->user('production-manager')];
        $department = Department::firstOrCreate(['code' => 'poultry'], ['name' => 'Poultry', 'is_active' => true]);
        $batch = AnimalGroup::create(['code' => 'B-001', 'department_id' => $department->id, 'purpose' => 'layer', 'received_date' => today()->subDays(300)->toDateString(), 'quantity_received' => 50, 'current_quantity' => 50, 'status' => 'active']);
        $common = ['animal_group_id' => $batch->id, 'department_id' => $department->id, 'recorded_by' => $worker->id, 'recorded_at' => now(), 'status' => 'submitted'];
        $eggs = EggCollection::create($common + ['collected_on' => today(), 'session' => 'morning', 'total_eggs' => 300]);
        $feed = FeedConsumption::create($common + ['used_on' => today(), 'feed_type' => 'mixed-feed', 'quantity_kg' => 40, 'bags' => 0, 'kg_per_bag' => 0]);
        $review = fn (User $by, string $type, int $id, string $decision) => $this->actingAs($by)->post(route('supervision.records.review', [$type, $id]), ['decision' => $decision, 'review_note' => 'Count again']);

        $review($sales, 'eggs', $eggs->id, 'returned')->assertSessionHasNoErrors();
        $review($production, 'poultry_feed', $feed->id, 'returned')->assertSessionHasNoErrors();
        $notices = Communication::where('recipient_id', $worker->id)->get();
        $this->assertCount(2, $notices);
        $this->assertStringContainsString('300 eggs', $notices[0]->body);
        $this->assertStringContainsString('Reason: Count again', $notices[0]->body);
        $this->assertSame(route('daily.index', [], false), $notices[0]->action_url);

        // A second click does not change the decision or tell the worker twice; approving sends nothing.
        $review($sales, 'eggs', $eggs->id, 'approved')->assertSessionHasErrors('decision');
        $this->assertSame('queried', $eggs->fresh()->status);
        $again = EggCollection::create($common + ['collected_on' => today(), 'session' => 'morning', 'total_eggs' => 290]);
        $review($sales, 'eggs', $again->id, 'approved')->assertSessionHasNoErrors();
        $this->assertSame(2, Communication::where('recipient_id', $worker->id)->count());
    }

    public function test_lockout_time_is_in_whole_minutes(): void
    {
        $user = $this->user('worker');
        $this->travelTo(now()->startOfSecond());
        foreach ([[870, '15 minutes'], [61, '2 minutes'], [20, '1 minute']] as [$seconds, $text]) {
            $user->forceFill(['locked_until' => now()->addSeconds($seconds)])->save();
            $this->post(route('login.store'), ['username' => $user->username, 'password' => 'secret-pass'])
                ->assertSessionHasErrors(['username' => "This account is locked. Try again in {$text}, or ask an administrator to unlock it."]);
        }
    }

    public function test_refused_actions_return_to_the_form_with_the_reason(): void
    {
        Route::middleware('web')->group(function () {
            Route::post('/_refuse', fn () => abort(422, 'Not enough stock.'));
            Route::post('/_refuse-silently', fn () => abort(422));
            Route::get('/_refuse', fn () => abort(422, 'Choose valid dates.'));
            Route::get('/_too-large', fn () => throw new PostTooLargeException);
        });
        $this->from('/form')->post('/_refuse', ['quantity' => 5, 'password' => 'x'])->assertRedirect('/form')
            ->assertSessionHasErrors(['action' => 'Not enough stock.'])->assertSessionHasInput('quantity', 5)->assertSessionMissing('_old_input.password');
        $this->from('/form')->post('/_refuse-silently')->assertRedirect('/form')->assertSessionHasErrors('action');
        $this->postJson('/_refuse')->assertStatus(422)->assertJson(['message' => 'Not enough stock.']);
        $this->get('/_refuse')->assertStatus(422)->assertSee('Choose valid dates.')->assertSee('Go back');
        $this->get('/_too-large')->assertStatus(413)->assertSee('choose a smaller file');
    }
}
