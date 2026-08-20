<?php

namespace Tests\Feature;

use App\Mail\ContactMessageMail;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ContactFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    public function test_contact_page_renders_form_correctly(): void
    {
        $response = $this->get('/contact');

        $response->assertStatus(200);
        $response->assertSee('Contact Support');
        $response->assertSee('ivanleedorillo@gmail.com');
        $response->assertSee('name="name"', false);
        $response->assertSee('name="email"', false);
        $response->assertSee('name="subject"', false);
        $response->assertSee('name="message"', false);
    }

    public function test_contact_form_validates_required_fields(): void
    {
        Mail::fake();

        $response = $this->post('/contact', []);

        $response->assertSessionHasErrors(['name', 'email', 'subject', 'message']);
        Mail::assertNothingSent();
    }

    public function test_contact_form_validates_email_format(): void
    {
        Mail::fake();

        $response = $this->post('/contact', [
            'name' => 'Alice Tester',
            'email' => 'invalid-email-address',
            'subject' => 'YouTube Download Issue',
            'message' => 'This is a valid test message with enough length.',
        ]);

        $response->assertSessionHasErrors(['email']);
        Mail::assertNothingSent();
    }

    public function test_contact_form_validates_minimum_message_length(): void
    {
        Mail::fake();

        $response = $this->post('/contact', [
            'name' => 'Alice Tester',
            'email' => 'alice@example.com',
            'subject' => 'YouTube Download Issue',
            'message' => 'Hi',
        ]);

        $response->assertSessionHasErrors(['message']);
        Mail::assertNothingSent();
    }

    public function test_contact_form_submits_successfully_and_sends_email_to_recipient(): void
    {
        Mail::fake();

        $response = $this->post('/contact', [
            'name' => 'John Doe',
            'email' => 'johndoe@example.com',
            'subject' => 'General Feedback / Suggestion',
            'message' => 'The download speed is impressive and UI is very smooth!',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHas('success');

        Mail::assertSent(ContactMessageMail::class, function (ContactMessageMail $mail) {
            $hasRecipient = $mail->hasTo('ivanleedorillo@gmail.com');
            $hasCorrectSubject = $mail->envelope()->subject === '[HorizonDownload Support] General Feedback / Suggestion';
            $hasCorrectReplyTo = $mail->hasReplyTo('johndoe@example.com');
            $hasCorrectData = $mail->name === 'John Doe'
                && $mail->email === 'johndoe@example.com'
                && $mail->contactSubject === 'General Feedback / Suggestion'
                && $mail->messageContent === 'The download speed is impressive and UI is very smooth!';

            return $hasRecipient && $hasCorrectSubject && $hasCorrectReplyTo && $hasCorrectData;
        });
    }

    public function test_contact_form_supports_json_request(): void
    {
        Mail::fake();

        $response = $this->postJson('/contact', [
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
            'subject' => 'TikTok Download Issue',
            'message' => 'TikTok video processing took slightly longer than expected.',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        Mail::assertSent(ContactMessageMail::class, function (ContactMessageMail $mail) {
            return $mail->hasTo('ivanleedorillo@gmail.com')
                && $mail->name === 'Jane Smith';
        });
    }

    public function test_contact_mailable_renders_all_required_details(): void
    {
        $mailable = new ContactMessageMail([
            'name' => 'Ivan Tester',
            'email' => 'tester@example.com',
            'subject' => 'DMCA / Copyright Notice',
            'message' => 'Detailed message regarding copyright query.',
            'submitted_at' => 'Friday, Aug 21, 2026 1:55 AM',
        ]);

        $rendered = $mailable->render();

        $this->assertStringContainsString('Ivan Tester', $rendered);
        $this->assertStringContainsString('tester@example.com', $rendered);
        $this->assertStringContainsString('DMCA / Copyright Notice', $rendered);
        $this->assertStringContainsString('Detailed message regarding copyright query.', $rendered);
        $this->assertStringContainsString('Friday, Aug 21, 2026 1:55 AM', $rendered);
        $this->assertStringContainsString('ivanleedorillo@gmail.com', $rendered);
    }
}
