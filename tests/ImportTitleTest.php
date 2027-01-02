<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WpCarve\Admin\ImportExport;
use WpCarve\Admin\PostEditor;
use WpCarve\Converter;

class ImportTitleTest extends TestCase
{
    /**
     * WordPress unslashes what it inserts.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATypedTitleKeepsItsBackslashes(): void
    {
        eval('namespace WpCarve\Admin; function is_uploaded_file(string $file): bool { return is_file($file); }');
        eval('
            function check_admin_referer(string $action): int { return 1; }
            function sanitize_file_name(string $name): string { return $name; }
            function wp_insert_post(array $post): int { throw new RuntimeException(stripslashes($post["post_title"])); }
        ');
        $GLOBALS['_wpcarve_test_caps'][0]['edit_posts'] = true;
        $title = 'Using C:\Tools\Carve';
        $_POST = ['wpcarve_title' => wp_slash($title), 'title' => wp_slash($title)];
        $_FILES['wpcarve_file'] = ['tmp_name' => __DIR__ . '/fixtures/assets/math.crv', 'name' => 'math.crv', 'error' => 0];

        foreach ([(new ImportExport())->handleImport(...), (new PostEditor(new Converter([])))->createDocument(...)] as $create) {
            try {
                $create();
                $this->fail('No post was inserted.');
            } catch (RuntimeException $inserted) {
                $this->assertSame($title, $inserted->getMessage());
            }
        }
    }
}
