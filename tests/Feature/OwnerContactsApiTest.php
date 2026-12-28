<?php

use App\Models\User;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactGroup;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Crm\Models\CrmLead;
use App\Modules\Leads\Models\Lead;
use App\Modules\PlansSubscriptions\Services\SubscriptionAccessService;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceRole;
use App\Modules\Workspaces\Models\WorkspaceRolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config(['sanctum.stateful' => ['owner.test']]);
    $this->withHeader('Origin', 'https://owner.test');
    $access = Mockery::mock(SubscriptionAccessService::class)->makePartial();
    $access->shouldReceive('canUseServices')->andReturn(true);
    $access->shouldReceive('currentForWorkspace')->andReturn(null);
    app()->instance(SubscriptionAccessService::class, $access);

    $this->owner = User::factory()->create();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active', 'owner_id' => $this->owner->id]);
    $this->other = Workspace::query()->create(['name' => 'Two', 'slug' => 'two', 'status' => 'active', 'owner_id' => User::factory()->create()->id]);
    $this->url = "/api/v1/owner/workspaces/{$this->store->id}";
    $this->actingAs($this->owner->fresh(), 'web');
});

function ownerContact(Workspace $store, string $name, string $phone, array $more = []): Contact
{
    return Contact::query()->create(['workspace_id' => $store->id, 'name' => $name, 'phone' => $phone, 'opt_in_status' => 'subscribed', ...$more]);
}

it('adds, finds, changes and deletes contacts of this store only', function (): void {
    $hidden = ownerContact($this->other, 'Hidden', '+8801711000009');
    $tag = ContactTag::query()->create(['workspace_id' => $this->store->id, 'name' => 'VIP', 'slug' => 'vip', 'color' => '#111111']);
    $id = $this->postJson("{$this->url}/contacts", ['name' => 'Rahim', 'phone' => '+8801711000001', 'opt_in_status' => 'subscribed', 'tag_ids' => [$tag->id], 'custom_fields' => ['size' => 'L']])->assertCreated()->json('data.id');

    $this->getJson("{$this->url}/contacts?q=Rahim")->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.tags.0.name', 'VIP')->assertJsonPath('data.0.details.size', 'L')->assertJsonPath('meta.tags.0.id', $tag->id);
    $this->getJson("{$this->url}/contacts/search?q=Hidden")->assertOk()->assertJsonCount(0, 'data');
    $this->putJson("{$this->url}/contacts/{$id}", ['name' => 'Karim', 'phone' => '+8801711000001'])->assertOk();
    $this->getJson("{$this->url}/contacts/{$id}")->assertOk()->assertJsonPath('data.name', 'Karim')->assertJsonPath('data.tasks', []);

    foreach (['getJson', 'deleteJson'] as $method) {
        $this->{$method}("{$this->url}/contacts/{$hidden->id}")->assertNotFound();
    }
    $this->putJson("{$this->url}/contacts/{$hidden->id}", ['name' => 'X', 'phone' => '+8801711000009'])->assertNotFound();
    $this->deleteJson("{$this->url}/contacts/bulk", ['ids' => [$id, $hidden->id]])->assertOk();
    expect(Contact::query()->find($id))->toBeNull()->and($hidden->fresh())->not->toBeNull();
});

it('keeps the people of a hand-picked group when only its name changes', function (): void {
    [$one, $two] = [ownerContact($this->store, 'One', '+8801711000001'), ownerContact($this->store, 'Two', '+8801711000002')];
    $hidden = ownerContact($this->other, 'Hidden', '+8801711000009');
    $id = $this->postJson("{$this->url}/groups", ['name' => 'Buyers', 'type' => 'static'])->assertCreated()->json('data.id');

    $this->postJson("{$this->url}/contacts/bulk/group", ['ids' => [$one->id, $hidden->id], 'group_id' => $id])->assertOk();
    $this->postJson("{$this->url}/groups/{$id}/contacts", ['ids' => [$two->id, $hidden->id]])->assertOk();
    $this->putJson("{$this->url}/groups/{$id}", ['name' => 'Best buyers', 'type' => 'static'])->assertOk();
    $this->getJson("{$this->url}/groups/{$id}")->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.group.name', 'Best buyers');
    $this->deleteJson("{$this->url}/groups/{$id}/contacts/{$one->id}")->assertOk();
    expect(ContactGroup::query()->find($id)->contacts()->pluck('contacts.id')->all())->toBe([$two->id]);

    $rules = $this->postJson("{$this->url}/groups", ['name' => 'Named One', 'type' => 'dynamic', 'rules' => [['field' => 'name', 'operator' => '=', 'value' => 'One', 'boolean' => 'and']]])->assertCreated()->json('data.id');
    $this->getJson("{$this->url}/groups/{$rules}")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'One');
    $this->postJson("{$this->url}/contacts/bulk/group", ['ids' => [$two->id], 'group_id' => $rules])->assertUnprocessable();
    $foreign = ContactGroup::query()->create(['workspace_id' => $this->other->id, 'name' => 'F', 'slug' => 'f', 'type' => 'static']);
    $this->getJson("{$this->url}/groups/{$foreign->id}")->assertNotFound();
    $this->deleteJson("{$this->url}/groups/{$foreign->id}")->assertNotFound();
});

it('lets a tag keep its name when only its colour changes', function (): void {
    $id = $this->postJson("{$this->url}/tags", ['name' => 'VIP', 'color' => '#111111'])->assertCreated()->json('data.id');
    $this->postJson("{$this->url}/tags", ['name' => 'VIP', 'color' => '#222222'])->assertUnprocessable();
    $this->putJson("{$this->url}/tags/{$id}", ['name' => 'VIP', 'color' => '#333333'])->assertOk();
    $this->getJson("{$this->url}/tags")->assertOk()->assertJsonPath('data.0', ['id' => $id, 'name' => 'VIP', 'color' => '#333333', 'contacts' => 0]);
});

it('imports a contact file once, after the columns are checked', function (): void {
    $file = UploadedFile::fake()->createWithContent('people.csv', "Full name,Mobile,Shoe\nRahim,01711000001,42\nNobody,,41\n");
    $read = $this->post("{$this->url}/imports", ['file' => $file, 'default_country' => 'BD', 'mark_optin' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.total', 2)->json('data');
    expect(Contact::query()->count())->toBe(0);

    $this->postJson("{$this->url}/imports/{$read['id']}/process", ['column_mapping' => ['Full name' => 'name']])->assertUnprocessable()->assertJsonValidationErrors('column_mapping');
    $map = ['column_mapping' => ['Full name' => 'name', 'Mobile' => 'phone', 'Shoe' => 'custom_shoe']];
    $this->postJson("{$this->url}/imports/{$read['id']}/process", $map)->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.skipped', 1)->assertJsonCount(1, 'data.problems');
    expect(Contact::query()->first())->phone->toBe('+8801711000001')->custom_fields->toBe(['shoe' => '42']);
    $this->postJson("{$this->url}/imports/{$read['id']}/process", $map)->assertUnprocessable();
    $this->getJson("{$this->url}/imports")->assertOk()->assertJsonPath('data.0.status', 'completed');
});

it('runs a deal from the first stage to won', function (): void {
    $contact = ownerContact($this->store, 'Rahim', '+8801711000001');
    $hidden = ownerContact($this->other, 'Hidden', '+8801711000009');
    $board = $this->getJson("{$this->url}/crm")->assertOk()->json('data');
    $stages = collect($board['pipelines'])->firstWhere('id', $board['pipeline_id'])['stages'];

    $this->postJson("{$this->url}/crm/leads", ['contact_id' => $hidden->id, 'title' => 'No', 'pipeline_id' => $board['pipeline_id'], 'stage_id' => $stages[0]['id']])->assertNotFound();
    $id = $this->postJson("{$this->url}/crm/leads", ['contact_id' => $contact->id, 'title' => 'Ten shirts', 'value' => '120.50', 'source' => 'manual', 'pipeline_id' => $board['pipeline_id'], 'stage_id' => $stages[0]['id']])->assertCreated()->json('data.id');
    $this->putJson("{$this->url}/crm/leads/{$id}/stage", ['stage_id' => $stages[1]['id']])->assertOk();
    $this->postJson("{$this->url}/crm/leads/{$id}/notes", ['description' => 'Wants blue'])->assertCreated();
    $task = $this->postJson("{$this->url}/crm/tasks", ['title' => 'Call', 'priority' => 'normal', 'contact_id' => $contact->id, 'lead_id' => $id, 'due_at' => now()->addDay()->toDateTimeString()])->assertCreated()->json('data.id');
    $this->getJson("{$this->url}/crm/leads/{$id}")->assertOk()->assertJsonPath('data.stage_id', $stages[1]['id'])->assertJsonPath('data.tasks.0.id', $task)->assertJsonFragment(['description' => 'Wants blue']);
    $this->postJson("{$this->url}/crm/tasks/{$task}/complete")->assertOk();
    $this->postJson("{$this->url}/crm/tasks/{$task}/cancel")->assertUnprocessable();
    $this->postJson("{$this->url}/crm/leads/{$id}/won")->assertOk();
    expect(CrmLead::query()->find($id)->status->value)->toBe('won');
    $this->getJson("{$this->url}/crm?status=won")->assertOk()->assertJsonPath('data.leads.0.contact.name', 'Rahim');
});

it('turns leads into contacts and keeps the stage when only details change', function (): void {
    $lead = Lead::query()->create(['workspace_id' => $this->store->id, 'name' => 'Shop', 'phone' => '+8801711000005', 'stage' => 'contacted', 'source' => 'google_places', 'verification_status' => 'unverified', 'score' => 40, 'metadata' => ['website_uri' => 'javascript:alert(1)', 'raw' => 'private']]);
    $hidden = Lead::query()->create(['workspace_id' => $this->other->id, 'name' => 'Hidden', 'stage' => 'new', 'source' => 'manual']);

    $this->getJson("{$this->url}/leads")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.website', null)->assertDontSee('private');
    $this->putJson("{$this->url}/leads/{$lead->id}", ['name' => 'Shop Two', 'phone' => '+8801711000005'])->assertOk();
    expect($lead->fresh())->stage->toBe('contacted')->source->toBe('google_places')->score->toBe(40);
    $this->postJson("{$this->url}/leads/{$lead->id}/convert", [])->assertOk();
    expect(Contact::query()->where('workspace_id', $this->store->id)->value('phone'))->toBe('+8801711000005');
    $this->deleteJson("{$this->url}/leads/{$hidden->id}")->assertNotFound();
    $this->postJson("{$this->url}/leads/{$hidden->id}/convert", [])->assertNotFound();
});

it('gives staff only what their role allows', function (): void {
    $staff = User::factory()->create();
    $role = WorkspaceRole::query()->create(['workspace_id' => $this->store->id, 'name' => 'Limited', 'is_system' => false]);
    WorkspaceRolePermission::query()->create(['workspace_id' => $this->store->id, 'workspace_role_id' => $role->id, 'permission_name' => 'contacts.assigned_only']);
    $this->store->members()->attach($staff, ['workspace_role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
    ownerContact($this->store, 'Mine', '+8801711000001', ['assigned_to' => $staff->id]);
    $notMine = ownerContact($this->store, 'Not mine', '+8801711000002');
    $this->actingAs($staff->fresh(), 'web');

    $this->getJson("{$this->url}/contacts")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Mine');
    $this->getJson("{$this->url}/contacts/{$notMine->id}")->assertNotFound();
    foreach (['postJson' => 'contacts', 'getJson' => 'groups', 'deleteJson' => 'contacts/bulk'] as $method => $path) {
        $this->{$method}("{$this->url}/{$path}")->assertForbidden();
    }
    $this->getJson("{$this->url}/crm")->assertForbidden();
    $this->getJson("{$this->url}/leads")->assertForbidden();
});
