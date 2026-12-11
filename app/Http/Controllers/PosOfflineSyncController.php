<?php

namespace App\Http\Controllers;

use App\Http\Requests\SalesVoucherRequest;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Services\PosOfflineSync;
use App\Services\PosOfflinePilot;
use App\Services\PosOfflineRecovery;
use App\Services\PosSyncException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class PosOfflineSyncController extends Controller
{
    public function session(Request $request): JsonResponse
    {
        $this->scope($request);

        return $this->response(['token' => $request->session()->token()]);
    }

    public function submit(Request $request, PosOfflineSync $sync): JsonResponse
    {
        abort_unless($request->isJson(), 415, 'Send a JSON request.');
        try {
            $body = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(400, 'Malformed JSON request.');
        }
        abort_unless(is_object($body), 400, 'Send a JSON object.');
        $scope = $this->scope($request);
        $data = $request->validate([
            'action' => ['required', 'in:register,verify,submit,recovery-check'],
            'device_uuid' => ['required', 'uuid'],
            'device_secret' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'transaction_uuid' => ['required_if:action,verify,submit', 'uuid'],
            'recovery_source_uuid' => ['required_if:action,recovery-check', 'uuid'],
            'source' => ['required_if:action,verify', 'in:online,offline'],
            'manual_retry' => ['sometimes', 'boolean'],
        ]);
        $deviceUuid = strtolower($data['device_uuid']);
        if ($data['action'] === 'register') {
            abort_unless(config('pos.offline_enabled'), 404);
            $sync->register($scope, $deviceUuid, $data['device_secret']);

            return $this->response(['registered' => true]);
        }

        $device = $sync->device($scope, $deviceUuid, $data['device_secret'],
            includeRevoked: config('pos.offline_enabled') && $data['action'] === 'submit' && !isset($data['recovery_source_uuid']));
        $recoverySource = isset($data['recovery_source_uuid']) ? strtolower($data['recovery_source_uuid']) : null;
        if ($recoverySource !== null) {
            PosOfflineRecovery::authorize($device, $recoverySource);
        }
        if ($data['action'] === 'recovery-check') {
            return $this->response(['authorized' => true, 'device_uuid' => $deviceUuid, 'source_uuid' => $recoverySource]);
        }
        $uuid = strtolower($data['transaction_uuid']);
        if ($data['action'] === 'verify' && $data['source'] === 'online') {
            return $this->response($sync->verify($device, $uuid, $data['source']));
        }

        $bill = $request->validate([
            'temporary_reference' => ['required', 'string', 'max:64'],
            'created_at' => ['required', 'date', 'before_or_equal:now'],
            'grand_total' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
            'payload' => ['required', 'array'],
        ]);
        $rules = (new SalesVoucherRequest)->rules();
        $rules['status'] = ['required', 'in:approved'];
        $rules['sale_type'] = ['required', 'in:cash'];
        $rules['payments'] = ['nullable', 'array', 'max:1'];
        $rules['payments.*.amount'][] = 'decimal:0,2';
        $rules['items.*.quantity'][] = 'decimal:0,3';
        $rules['items.*.free_quantity'][] = 'decimal:0,3';
        $bill['payload'] = Validator::make($bill['payload'], $rules)->validate();
        if ($data['action'] === 'verify') {
            return $this->response($sync->verify($device, $uuid, 'offline', $bill, $recoverySource));
        }

        if (! config('pos.offline_enabled')) {
            $result = $sync->verify($device, $uuid, 'offline', $bill, $recoverySource);
            abort_unless($result['state'] === 'synced', 404);

            return $this->response($result);
        }

        if ($recoverySource !== null) {
            $result = $sync->verify($device, $uuid, 'offline', $bill, $recoverySource);
            if ($result['state'] === 'synced') {
                return $this->response($result);
            }
            if (($result['reconciliation'] ?? null) !== 'not_found' || !($data['manual_retry'] ?? false)) {
                throw new PosSyncException('recovery_review', 'Review the original payment and invoice before posting this restored bill.');
            }
        }

        return $this->response($sync->post($device, $uuid, $bill, (bool) ($data['manual_retry'] ?? false), $recoverySource));
    }

    private function scope(Request $request): array
    {
        $user = $request->user();
        if (! $user->is_active || ! AppController::canOpen('pos') || ! (new SalesVoucherRequest)->setUserResolver(fn () => $user)->authorize()) {
            throw new PosSyncException('scope_changed', 'This operator no longer has access to POS.', 403);
        }
        $data = $request->validate(array_fill_keys(['operator_id', 'business_id', 'branch_id', 'warehouse_id'], ['required', 'integer', 'min:1']));
        $scope = array_map('intval', $data);
        if ($scope['operator_id'] !== (int) $user->id || $scope['business_id'] !== AppController::businessId()
            || (AppController::roleId() !== 1 && $scope['branch_id'] !== AppController::branchId())
            || ! Branch::query()->where('business_id', $scope['business_id'])->where('status', 'active')->whereKey($scope['branch_id'])->exists()
            || ! Warehouse::query()->where('business_id', $scope['business_id'])->where('branch_id', $scope['branch_id'])
                ->where('status', 'active')->whereKey($scope['warehouse_id'])->exists()) {
            throw new PosSyncException('scope_changed', 'Sign in to the authorized company, branch, and warehouse to synchronize this bill.', 403);
        }

        PosOfflinePilot::authorize($scope);

        return $scope;
    }

    private function response(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
