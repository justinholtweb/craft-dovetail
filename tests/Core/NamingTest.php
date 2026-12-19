<?php

namespace JustinHoltWeb\Dovetail\Tests\Core;

use JustinHoltWeb\Dovetail\Contract\Naming;
use PHPUnit\Framework\TestCase;

class NamingTest extends TestCase
{
    public function testSnakeCase(): void
    {
        $this->assertSame('featured_image', Naming::snake('featuredImage'));
        $this->assertSame('seo_title', Naming::snake('SEOTitle'));
        $this->assertSame('seo_title', Naming::snake('SEO title'));
        $this->assertSame('f_3d_view', Naming::snake('3dView'));
        $this->assertSame('field', Naming::snake('—'));
    }

    public function testPascalCase(): void
    {
        $this->assertSame('BlogArticle', Naming::pascal('blog', 'article'));
        $this->assertSame('NewsItem', Naming::pascal('news_item'));
        $this->assertSame('F3dView', Naming::pascal('3dView'));
    }

    public function testColumnsAvoidDovetailsOwn(): void
    {
        $this->assertSame('field_slug', Naming::column('slug'));
        $this->assertSame('field_title', Naming::column('title'));
        $this->assertSame('summary', Naming::column('summary'));
    }

    public function testTableNames(): void
    {
        $this->assertSame('dovetail_blog_article', Naming::table('blog', 'article'));
        $this->assertSame('dovetail_news', Naming::table('news', 'news'));

        $long = Naming::table(str_repeat('section', 6), str_repeat('type', 6), 'craft_');
        $this->assertLessThanOrEqual(64 - strlen('craft_'), strlen($long));
        $this->assertNotSame($long, Naming::table(str_repeat('section', 6), str_repeat('type', 6) . 'x', 'craft_'));
    }

    public function testEntryStructNames(): void
    {
        $this->assertSame('News', Naming::entryStruct('news', 'news'));
        $this->assertSame('BlogArticle', Naming::entryStruct('blog', 'article'));
    }

    public function testUniqueIsCaseInsensitive(): void
    {
        $taken = [];
        $this->assertSame('Page', Naming::unique('Page', $taken));
        $this->assertSame('page2', Naming::unique('page', $taken));
        $this->assertSame('Page3', Naming::unique('Page', $taken));
    }
}
