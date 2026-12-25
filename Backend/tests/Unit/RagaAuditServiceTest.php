<?php

namespace Tests\Unit;

use App\Services\RagaApiAuditService;
use App\Services\RagaRecommendationAuditService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class RagaAuditServiceTest extends TestCase
{
    private function audit(): RagaRecommendationAuditService
    {
        return app(RagaRecommendationAuditService::class);
    }

    private function requestWithUser(?object $user): Request
    {
        $request = Request::create('/api/admin/raga-recommendations/dasha-bhukti', 'POST', [
            // Frontend-supplied values must never influence server-derived actor info.
            'actor_type' => 'GUEST',
            'access_source' => 'MOBILE_APP',
            'actor_id' => 99999,
        ]);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_resolve_actor_derives_admin_context_server_side_and_ignores_frontend_values(): void
    {
        $admin = new \App\Models\AdminUser();
        $admin->id = 7;
        $admin->is_active = true;

        $actor = $this->audit()->resolveActor($this->requestWithUser($admin));

        $this->assertSame('ADMIN_LAB', $actor['access_source']);
        $this->assertSame('ADMIN', $actor['actor_type']);
        $this->assertSame(7, $actor['actor_id']);
    }

    public function test_resolve_actor_maps_non_admin_authenticated_user_to_customer(): void
    {
        $customer = new \App\Models\User();
        $customer->id = 42;

        $actor = $this->audit()->resolveActor($this->requestWithUser($customer));

        $this->assertSame('CUSTOMER', $actor['actor_type']);
        $this->assertSame(42, $actor['actor_id']);
    }

    public function test_resolve_actor_without_user_is_guest(): void
    {
        $actor = $this->audit()->resolveActor($this->requestWithUser(null));

        $this->assertSame('GUEST', $actor['actor_type']);
        $this->assertNull($actor['actor_id']);
    }

    public function test_request_id_is_unique_per_operation(): void
    {
        $a = $this->audit()->newRequestId();
        $b = $this->audit()->newRequestId();

        $this->assertNotSame($a, $b);
        $this->assertStringStartsWith('raga-', $a);
    }

    public function test_status_for_result_maps_found_unavailable_and_no_match(): void
    {
        $audit = $this->audit();

        $this->assertSame('SUCCESS', $audit->statusForResult(['found' => true]));
        $this->assertSame('UNAVAILABLE', $audit->statusForResult(['found' => false, 'message' => 'Recommendation data for this Lagnam is not yet available.']));
        $this->assertSame('NO_MATCH', $audit->statusForResult(['found' => false, 'message' => 'No exact matching recommendation rule was found.']));
    }

    public function test_status_for_exception_distinguishes_validation_provider_and_system_errors(): void
    {
        $audit = $this->audit();

        $validation = $audit->statusForException(ValidationException::withMessages(['x' => ['Bad input.']]));
        $this->assertSame('VALIDATION_ERROR', $validation['status']);
        $this->assertSame(422, $validation['http_status']);
        $this->assertSame('Bad input.', $validation['error_message']);

        $connection = $audit->statusForException(new ConnectionException('cURL error 28: Operation timed out'));
        $this->assertSame('PROVIDER_ERROR', $connection['status']);
        $this->assertSame(504, $connection['http_status']);

        $provider = $audit->statusForException(new RuntimeException('AstrologyAPI error (HTTP 401): unauthorized'));
        $this->assertSame('PROVIDER_ERROR', $provider['status']);
        $this->assertSame(502, $provider['http_status']);

        $system = $audit->statusForException(new RuntimeException('Something else'));
        $this->assertSame('SYSTEM_ERROR', $system['status']);
        $this->assertSame(500, $system['http_status']);
        // Sanitized: internal message not leaked for generic system errors.
        $this->assertStringNotContainsString('Something else', $system['error_message']);
    }

    public function test_result_snapshot_preserves_exact_order_and_duplicate_raga_numbers(): void
    {
        $result = [
            'found' => true,
            'recommendation_type' => 'dasha_bhukti',
            'input' => ['lagna_code' => 'mesham', 'dasha_lord' => 'mars', 'dasha_house' => 4, 'bhukti_lord' => 'saturn', 'bhukti_house' => 9],
            'matched_rule' => ['id' => 123, 'source_excel_reference' => 'Sheet1!A10', 'source_serial' => 10, 'extra_internal' => 'ignored-not-kept?'],
            'recommendations' => [
                ['position' => 1, 'raga_number' => 15, 'raga_name_ta' => 'A', 'raga_name_en' => 'Mayamalavagowla'],
                ['position' => 2, 'raga_number' => 15, 'raga_name_ta' => 'A', 'raga_name_en' => 'Mayamalavagowla'],
                ['position' => 3, 'raga_number' => 20, 'raga_name_ta' => 'B', 'raga_name_en' => 'Natabhairavi'],
            ],
        ];

        $snapshot = $this->audit()->resultSnapshot($result);

        $this->assertSame([15, 15, 20], array_column($snapshot['recommendations'], 'raga_number'));
        $this->assertSame([1, 2, 3], array_column($snapshot['recommendations'], 'position'));
        $this->assertSame(123, $snapshot['matched_rule']['id']);
        $this->assertSame('Sheet1!A10', $snapshot['matched_rule']['source_excel_reference']);
        $this->assertSame(123, $this->audit()->matchedRuleId($result));
    }

    public function test_api_payload_status_handles_missing_and_expired_payloads(): void
    {
        $apiAudit = app(RagaApiAuditService::class);

        $missing = $apiAudit->payloadStatus(null, null);
        $this->assertFalse($missing['available']);

        $expired = $apiAudit->payloadStatus('enc:v1:abc', now()->subDay());
        $this->assertFalse($expired['available']);
        $this->assertStringContainsString('expired', $expired['reason']);

        $available = $apiAudit->payloadStatus('enc:v1:abc', now()->addDays(10));
        $this->assertTrue($available['available']);
    }

    public function test_api_decode_payload_plain_json_fallback_and_error_handling(): void
    {
        $apiAudit = app(RagaApiAuditService::class);

        $this->assertNull($apiAudit->decodePayload(null));
        $this->assertSame(['a' => 1], $apiAudit->decodePayload('{"a":1}'));

        $broken = $apiAudit->decodePayload('enc:v1:not-valid-ciphertext');
        $this->assertIsArray($broken);
        $this->assertSame('decrypt_failed', $broken['_reason']);
    }
}
