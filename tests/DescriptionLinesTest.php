<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** New lines in an assignment or exam description are stored, returned and shown. The look was checked in a browser. */
final class DescriptionLinesTest extends ApiTestCase
{
    public function testNewLinesSurviveAndThePagesKeepThem(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $text = "first line\nsecond line\n\nfourth <b>line</b>";
        $a = $this->json($adm->post('/api/admin/assignments', ['title' => 'A', 'description' => $text, 'status' => 'published']), 201)['assignment']['id'];
        $e = $this->json($adm->post('/api/admin/exams', ['title' => 'E', 'description' => $text, 'examAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400), 'status' => 'published']), 201)['exam']['id'];
        $this->assertSame($text, $this->json($s->get("/api/assignments/$a"))['assignment']['description']);
        $this->assertSame($text, $this->json($s->get("/api/exams/$e"))['exam']['description']);

        $root = dirname(__DIR__) . '/public/assets';
        foreach (['assignment', 'assignments', 'exam', 'exams'] as $page) {
            $js = (string) file_get_contents("$root/js/pages/student/$page.js");
            $this->assertTrue(str_contains($js, "h('p', { class: 'keep-lines' },"), "$page keeps the lines");
            $this->assertFalse(str_contains($js, 'innerHTML'), "$page writes text only");
        }
        $this->assertTrue(str_contains((string) file_get_contents("$root/css/components.css"), '.keep-lines { white-space: pre-line;'));
    }
}
