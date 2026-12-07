<?php
declare(strict_types=1);

namespace UniPrint\Tests\Unit;

use PHPUnit\Framework\TestCase;
use UniPrint\Core\ApiException;
use UniPrint\Core\Jwt;
use UniPrint\Core\Validator;
use UniPrint\Services\PdfInspector;
use UniPrint\Services\Sessions;
use UniPrint\Support\SamplePdf;

/** JWT, input validation, upload sniffing and session helpers. */
final class SecurityTest extends TestCase
{
    public function testJwtRoundTripKeepsClaims(): void
    {
        $token = Jwt::encode(['sub' => 9, 'role' => 'student', 'sid' => 3]);
        $payload = Jwt::decode($token);
        self::assertSame(9, $payload['sub']);
        self::assertSame(3, $payload['sid']);
    }

    public function testJwtWithEditedPayloadIsRejected(): void
    {
        [$h, , $s] = explode('.', Jwt::encode(['sub' => 9, 'role' => 'student']));
        $forged = $h . '.' . rtrim(strtr(base64_encode(json_encode(['sub' => 9, 'role' => 'admin', 'exp' => time() + 999])), '+/', '-_'), '=') . '.' . $s;
        $this->expectExceptionObject(ApiException::unauthorized('Invalid token signature.'));
        Jwt::decode($forged);
    }

    public function testExpiredJwtIsRejected(): void
    {
        $this->expectException(ApiException::class);
        Jwt::decode(Jwt::encode(['sub' => 1, 'role' => 'student'], -10));
    }

    public function testValidatorCleansAndCasts(): void
    {
        $clean = Validator::check(
            ['email' => ' a@b.co ', 'copies' => '3', 'duplex' => 'true'],
            ['email' => 'required|email', 'copies' => 'int|min:1', 'duplex' => 'bool']
        );
        self::assertSame(['email' => 'a@b.co', 'copies' => 3, 'duplex' => true], $clean);
    }

    public function testValidatorReportsEveryBadField(): void
    {
        try {
            Validator::check(['email' => 'nope', 'name' => 'X'], ['email' => 'required|email', 'name' => 'string|min:2', 'password' => 'required']);
            self::fail('should throw');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
            self::assertSame(['email', 'name', 'password'], array_keys($e->fields));
        }
    }

    public function testPdfPageCountAndSignature(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($tmp, SamplePdf::make(7, [2]));
        self::assertSame(7, PdfInspector::countPages($tmp));
        self::assertTrue(PdfInspector::isPdf($tmp));
        file_put_contents($tmp, '<?php echo "not a pdf";');
        self::assertFalse(PdfInspector::isPdf($tmp), 'a PHP file renamed to .pdf is rejected');
        unlink($tmp);
    }

    public function testDeviceNamesFromUserAgent(): void
    {
        self::assertSame('Chrome on Windows', Sessions::describe('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'));
        self::assertSame('Safari on iOS', Sessions::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'));
        self::assertSame('Edge on Windows', Sessions::describe('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36 Edg/131.0'));
        self::assertSame('Unknown device', Sessions::describe(''));
    }
}
