<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Lang;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_literal_translation_keys_resolve_in_both_languages(): void
    {
        // Match complete literal keys, leaving concatenated names to the catalog checks below.
        $pattern = <<<'REGEX'
        ~(?:\b__|\btrans(?:_choice)?|@lang|\bLang::(?:get|choice))\s*\(\s*['"]((?:app|staff|validation)\.[\w.-]+)['"]\s*[,)]~
        REGEX;

        $keys = [];
        foreach ([app_path(), resource_path('views'), base_path('routes')] as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() === 'php') {
                    preg_match_all($pattern, $file->getContents(), $matches);
                    array_push($keys, ...$matches[1]);
                }
            }
        }

        $this->assertTranslationsExist($keys);
    }

    public function test_permission_labels_groups_and_gsb_products_resolve_in_both_languages(): void
    {
        $this->seed(AccessControlSeeder::class);

        $keys = [];
        foreach (Permission::where('guard_name', 'web')->pluck('name') as $name) {
            $keys[] = 'app.permissions.'.$name;
            $keys[] = 'app.admin.groups.permission_groups.'.str($name)->before('.');
        }
        foreach (array_keys(config('services.gsb.services')) as $product) {
            $keys[] = 'app.admin.integrations.gsb_products.'.$product;
        }

        $this->assertTranslationsExist($keys);
    }

    private function assertTranslationsExist(array $keys): void
    {
        $this->assertNotEmpty($keys);
        $missing = [];
        foreach (array_unique($keys) as $key) {
            foreach (['ar', 'en'] as $locale) {
                $label = Lang::get($key, [], $locale, false);
                if (blank($label) || $label === $key) {
                    $missing[$key][] = $locale;
                }
            }
        }

        $this->assertSame([], $missing, 'Missing translations');
    }

    public function test_guest_can_switch_to_arabic_and_see_rtl_login_page(): void
    {
        $this->refreshApplicationWithLocale('ar');

        $response = $this->get('/ar/sign-in');
        $englishLoginUrl = LaravelLocalization::getLocalizedURL('en', route('login', [], false), [], true);
        $arabicLoginUrl = LaravelLocalization::getLocalizedURL('ar', route('login', [], false), [], true);

        $response->assertOk();
        $response->assertSee('dir="rtl"', false);
        $response->assertSee('تسجيل الدخول');
        $response->assertSee('إنشاء حساب');
        $response->assertSee('auth-password-recovery', false);
        $response->assertSee(__('app.auth.forgot_password'));
        $response->assertSee($englishLoginUrl, false);
        $response->assertDontSee($arabicLoginUrl, false);

        $this->get('/ar/forgot-password')->assertOk();
    }

    public function test_arabic_otp_page_isolates_the_masked_phone_and_code_from_rtl_prose(): void
    {
        $this->refreshApplicationWithLocale('ar');

        $user = User::factory()->create();

        $response = $this
            ->withSession([
                'pending_auth_user_id' => $user->getKey(),
                'pending_auth_phone' => '0791112233',
                'otp_debug_code' => '12345',
            ])
            ->get('/ar/verify-otp');

        $response
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('<bdi class="otp-phone" dir="ltr">******2233</bdi>', false)
            ->assertDontSee('0791112233')
            ->assertSee('id="otp-digits" dir="ltr"', false)
            ->assertSee('data-index="0"', false)
            ->assertSee('autofocus', false)
            ->assertSee('data-otp-autofocus="true"', false)
            ->assertSee('inputmode="numeric"', false)
            ->assertSee('focus({ preventScroll: true })', false);
    }

    public function test_authenticated_user_can_view_dashboard_in_arabic(): void
    {
        $this->refreshApplicationWithLocale('ar');

        $this->seed(AccessControlSeeder::class);

        $entity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Arabic User',
            'username' => 'arabic_user',
            'email' => 'arabic@example.com',
            'national_id' => '5566778899',
            'phone' => '0792223344',
            'status' => 'active',
            'password' => Hash::make('password123'),
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('rfc_reviewer');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this
            ->withSession(['current_entity_id' => $entity->getKey()])
            ->actingAs($user)
            ->get('/ar/dashboard');

        $response->assertRedirect(route('admin.dashboard'));

        $dashboardResponse = $this
            ->withSession(['current_entity_id' => $entity->getKey()])
            ->actingAs($user)
            ->get('/ar/control-panel');

        $dashboardResponse->assertOk();
        $dashboardResponse->assertSee('الهيئة الملكية الأردنية للأفلام');
        $dashboardResponse->assertSee(__('app.admin.dashboard.title'));
        $dashboardResponse->assertSee(__('app.admin.dashboard.operational_kpis_title'));
        $dashboardResponse->assertSee('dashboard-demo2-shell', false);
        $dashboardResponse->assertDontSeeText('This is the temporary testing dashboard');
    }
}
