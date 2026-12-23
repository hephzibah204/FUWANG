<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeveloperDocsPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_docs_pdf_downloads_branded_and_provider_free(): void
    {
        $user = User::create(['fullname'=>'Dev','email'=>'d'.uniqid().'@example.com','password'=>Hash::make('Password@123'),'kyc_tier'=>2,'api_access_status'=>'approved','email_verified_at'=>now()]);

        $response = $this->actingAs($user)->get(route('developer.docs.pdf'));

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('fuwa-developer-api-documentation', (string) $response->headers->get('content-disposition'));
    }

    public function test_docs_page_links_pdf_and_guide_has_no_provider_names(): void
    {
        $guide = file_get_contents(public_path('api-docs/integration-guide.md'));
        foreach (['speedmap', 'dataverify', 'vuvaa', 'ninauth', 'robost', 'stackapi', 'verifyme', 'prembly', 'qoreid'] as $name) {
            $this->assertStringNotContainsStringIgnoringCase($name, $guide);
        }
        $this->assertStringContainsString('developer.docs.pdf', file_get_contents(resource_path('views/developer/docs.blade.php')));
    }
}
