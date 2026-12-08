<?php

namespace App\Http\Controllers;

use App\Webhook;
use App\WebhookDelivery;
use App\Utils\WebhookUtil;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    protected $webhookUtil;

    public function __construct(WebhookUtil $webhookUtil)
    {
        $this->webhookUtil = $webhookUtil;
    }

    protected function authorizeManage()
    {
        if (! auth()->user()->can('webhook.manage')) {
            abort(403, 'Unauthorized action.');
        }
    }

    public function index()
    {
        $this->authorizeManage();
        $business_id = request()->session()->get('user.business_id');

        $webhooks = Webhook::where('business_id', $business_id)
            ->withCount('deliveries')
            ->orderBy('id', 'desc')
            ->get();
        $events = $this->webhookUtil->availableEvents();

        return view('webhooks.index')->with(compact('webhooks', 'events'));
    }

    public function create()
    {
        $this->authorizeManage();
        $events = $this->webhookUtil->availableEvents();
        unset($events['ping']);

        return view('webhooks.create')->with(compact('events'));
    }

    public function store(Request $request)
    {
        $this->authorizeManage();
        $input = $this->validated($request);
        $business_id = $request->session()->get('user.business_id');

        $webhook = Webhook::create([
            'business_id' => $business_id,
            'url' => $input['url'],
            'events' => $input['events'],
            'secret' => $this->webhookUtil->generateSecret(),
            'is_active' => 1,
            'created_by' => auth()->user()->id,
        ]);

        return redirect()->action([\App\Http\Controllers\WebhookController::class, 'show'], [$webhook->id])
            ->with('status', ['success' => true, 'msg' => __('webhook.created')]);
    }

    public function show($id)
    {
        $this->authorizeManage();
        $webhook = $this->find($id);
        $deliveries = $webhook->deliveries()->orderBy('id', 'desc')->limit(50)->get();
        $events = $this->webhookUtil->availableEvents();

        return view('webhooks.show')->with(compact('webhook', 'deliveries', 'events'));
    }

    public function edit($id)
    {
        $this->authorizeManage();
        $webhook = $this->find($id);
        $events = $this->webhookUtil->availableEvents();
        unset($events['ping']);

        return view('webhooks.edit')->with(compact('webhook', 'events'));
    }

    public function update(Request $request, $id)
    {
        $this->authorizeManage();
        $webhook = $this->find($id);
        $input = $this->validated($request);

        $webhook->url = $input['url'];
        $webhook->events = $input['events'];
        $webhook->is_active = $request->boolean('is_active');
        if ($request->boolean('regenerate_secret')) {
            $webhook->secret = $this->webhookUtil->generateSecret();
        }
        $webhook->save();

        return redirect()->action([\App\Http\Controllers\WebhookController::class, 'show'], [$webhook->id])
            ->with('status', ['success' => true, 'msg' => __('webhook.updated')]);
    }

    public function destroy($id)
    {
        $this->authorizeManage();
        $this->find($id)->delete();

        return ['success' => true, 'msg' => __('webhook.deleted')];
    }

    /**
     * Sends a ping synchronously so the admin sees the result immediately.
     */
    public function test($id)
    {
        $this->authorizeManage();
        $webhook = $this->find($id);
        $payload = $this->webhookUtil->buildPayload($webhook->business_id, 'ping', ['webhook_id' => $webhook->id]);
        $delivery = $this->webhookUtil->deliver($webhook, 'ping', $payload);

        return $this->deliveryResult($delivery);
    }

    public function resend($delivery_id)
    {
        $this->authorizeManage();
        $business_id = request()->session()->get('user.business_id');
        $delivery = WebhookDelivery::whereHas('webhook', function ($q) use ($business_id) {
            $q->where('business_id', $business_id);
        })->with('webhook')->findOrFail($delivery_id);

        $new_delivery = $this->webhookUtil->deliver($delivery->webhook, $delivery->event, $delivery->payload);

        return $this->deliveryResult($new_delivery);
    }

    protected function deliveryResult(WebhookDelivery $delivery)
    {
        if ($delivery->isSuccessful()) {
            return ['success' => true, 'msg' => __('webhook.delivery_ok', ['status' => $delivery->response_status])];
        }

        $reason = ! empty($delivery->error) ? $delivery->error : 'HTTP '.$delivery->response_status;

        return ['success' => false, 'msg' => __('webhook.delivery_failed', ['reason' => $reason])];
    }

    protected function find($id)
    {
        $business_id = request()->session()->get('user.business_id');

        return Webhook::where('business_id', $business_id)->findOrFail($id);
    }

    protected function validated(Request $request)
    {
        $allowed = array_keys($this->webhookUtil->availableEvents());
        $input = $request->validate([
            'url' => 'required|url|max:2048',
            'events' => 'required|array|min:1',
            'events.*' => 'in:'.implode(',', $allowed),
        ]);

        if (! $this->webhookUtil->isSafeUrl($input['url'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['url' => __('webhook.unsafe_url')]);
        }

        $input['events'] = array_values(array_unique($input['events']));

        return $input;
    }
}
