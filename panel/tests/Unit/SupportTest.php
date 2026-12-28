<?php

namespace Tests\Unit;

use App\Support\Domains;
use App\Support\Redactor;
use App\Support\SecretBox;
use RuntimeException;
use Tests\TestCase;

class SupportTest extends TestCase
{
    public function test_wildcard_covers_one_label_only(): void
    {
        $this->assertTrue(Domains::covers(['*.a.test'], 'X.a.test'));
        foreach (['a.test', 'x.y.a.test', 'xa.test', '*.a.test.evil'] as $d) {
            $this->assertFalse(Domains::covers(['*.a.test'], $d), $d);
        }
        $this->assertTrue(Domains::covers(['*.a.test'], '*.a.test'));
        $this->assertSame('www.a.test', Domains::sni(['10.0.0.1', '*.a.test']));
        $this->assertNull(Domains::sni(['10.0.0.1']));
    }

    public function test_redactor(): void
    {
        $t = Redactor::clean("password: abc123\nAuthorization: Bearer q.w.e\nmysql://u:pwku@db/x\n-----BEGIN PRIVATE KEY-----\nMIIabc\n-----END PRIVATE KEY-----\nKunci S3cr3tXy ".str_repeat('Ab1+', 30), ['S3cr3tXy']);
        foreach (['abc123', 'q.w.e', 'pwku', 'MIIabc', 'S3cr3tXy', 'Ab1+Ab1+'] as $s) {
            $this->assertStringNotContainsString($s, $t);
        }
    }

    public function test_secret_is_bound_to_its_column(): void
    {
        $c = SecretBox::seal('rahasia', 'a.b');
        $this->assertStringNotContainsString('rahasia', $c);
        $this->assertSame('rahasia', SecretBox::open($c, 'a.b'));
        $this->expectException(RuntimeException::class);
        SecretBox::open($c, 'a.c');
    }
}
