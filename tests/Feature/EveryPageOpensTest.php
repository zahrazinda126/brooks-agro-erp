<?php

namespace Tests\Feature;

use App\Models\{Department, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EveryPageOpensTest extends TestCase
{
    use RefreshDatabase;

    /** Catches e.g. a short "@php(...)" above an "@php ... @endphp" block, which swallows everything between them. */
    public function test_every_template_compiles_to_valid_php(): void
    {
        $broken = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) continue;
            try {
                token_get_all(Blade::compileString($file->getContents()), TOKEN_PARSE);
            } catch (\ParseError $error) {
                $broken[] = $file->getRelativePathname().': '.$error->getMessage();
            }
        }
        $this->assertSame([], $broken);
    }

    public static function roles(): array
    {
        return collect(['system-admin' => 'all', 'director' => 'all', 'ceo' => 'all', 'pa' => 'administration', 'hr-manager' => 'hr', 'finance-manager' => 'finance',
            'production-manager' => 'production', 'sales-manager' => 'sales', 'store-keeper' => 'inventory', 'inventory-officer' => 'inventory', 'department-manager' => 'poultry',
            'daily-supervisor' => 'poultry', 'veterinary-officer' => 'veterinary', 'agronomist' => 'garden', 'cashier' => 'sales', 'poultry-attendant' => 'poultry', 'casual-worker' => 'goats', 'read-only' => 'administration'])
            ->map(fn ($department, $role) => [$role, $department])->all();
    }

    #[DataProvider('roles')]
    public function test_no_menu_page_crashes(string $role, string $department): void
    {
        $this->seed();
        $user = User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'department_id' => Department::where('code', $department)->value('id'), 'is_active' => true, 'must_change_password' => false]);
        $this->actingAs($user);
        $home = $this->get(route($user->homeRoute()))->assertOk()->getContent();
        preg_match_all('/href="('.preg_quote(url('/'), '/').'\/[^"#]*)"/', $home, $links);

        $crashed = [];
        foreach (array_unique($links[1]) as $link) {
            $link = html_entity_decode($link);
            if (preg_match('/\.(css|js|png|ico|svg|webmanifest)(\?|$)|\/export|\/logout/', $link)) continue;
            $response = $this->get($link);
            if ($response->getStatusCode() >= 500) $crashed[] = $link.' '.substr((string) $response->exception?->getMessage(), 0, 200);
        }
        $this->assertSame([], $crashed);
    }

    public function test_the_daily_report_opens_for_hr_with_its_ad_hoc_form(): void
    {
        $this->seed();
        $hr = User::create(['username' => 'hr', 'name' => 'hr', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'hr-manager')->value('id'), 'department_id' => Department::where('code', 'hr')->value('id'), 'is_active' => true, 'must_change_password' => false]);
        $this->actingAs($hr)->get(route('daily-reports.index'))->assertOk()->assertSee('Save Ad Hoc Activities')->assertSee('Save report responses');
    }
}
