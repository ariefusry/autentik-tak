<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_ai_page_is_open_to_everyone_in_both_languages(): void
    {
        $this->get('/')->assertSee(route('ai'));
        foreach (['id' => ['Enam langkah', '99,4% kata benar', '18 dari 20'], 'en' => ['Six steps', '99.4% of words right', '18 of 20']] as $locale => $texts) {
            $page = $this->withSession(['locale' => $locale])->get('/cara-kerja-ai')->assertOk()->assertSeeInOrder($texts);
            $this->assertDoesNotMatchRegularExpression('/\b(ai|results)\.\w+/', strip_tags($page->getContent()));
        }
    }
}
