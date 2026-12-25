<?php

namespace App\Http\Controllers\Api\V1;

use App\Contact;
use App\Utils\ContactUtil;
use Illuminate\Http\Request;

class ContactController extends ApiController
{
    protected $contactUtil;

    public function __construct(ContactUtil $contactUtil)
    {
        $this->contactUtil = $contactUtil;
    }

    public function index(Request $request)
    {
        $types = $this->viewableTypes();
        if (empty($types)) {
            abort(403, 'Unauthorized action.');
        }

        $query = Contact::where('business_id', $this->businessId())
            ->whereIn('type', $types)
            ->orderBy('id', 'desc');

        if (in_array($request->input('type'), ['customer', 'supplier'])) {
            $query->whereIn('type', [$request->input('type'), 'both']);
        }

        if (! empty($request->input('search'))) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('supplier_business_name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%")
                    ->orWhere('contact_id', 'like', "%{$search}%");
            });
        }

        return $this->paginated($query->paginate($this->perPage()), function ($c) {
            return $this->formatContact($c);
        });
    }

    public function show($id)
    {
        $types = $this->viewableTypes();
        if (empty($types)) {
            abort(403, 'Unauthorized action.');
        }

        $contact = Contact::where('business_id', $this->businessId())
            ->whereIn('type', $types)
            ->findOrFail($id);

        $info = $this->contactUtil->getContactInfo($this->businessId(), $contact->id);
        $data = $this->formatContact($contact);
        $data['total_invoice'] = (float) $info->total_invoice;
        $data['invoice_received'] = (float) $info->invoice_received;
        $data['total_purchase'] = (float) $info->total_purchase;
        $data['purchase_paid'] = (float) $info->purchase_paid;
        $data['opening_balance'] = (float) $info->opening_balance;
        // what the customer still owes us, and what we still owe the supplier
        $data['sell_due'] = (float) $info->total_invoice - (float) $info->invoice_received;
        $data['purchase_due'] = (float) $info->total_purchase - (float) $info->purchase_paid;
        $data['opening_balance_due'] = (float) $info->opening_balance - (float) $info->opening_balance_paid;

        return response()->json(['data' => $data]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'type' => 'required|in:customer,supplier,both',
            'name' => 'required_without:supplier_business_name|max:191',
            'mobile' => 'required|max:191',
            'email' => 'nullable|email|max:191',
        ]);

        $type = $request->input('type');
        $needed = $type == 'both' ? ['customer.create', 'supplier.create'] : [$type.'.create'];
        foreach ($needed as $permission) {
            if (! auth()->user()->can($permission)) {
                abort(403, 'Unauthorized action.');
            }
        }

        $input = $request->only(['type', 'name', 'supplier_business_name', 'mobile', 'email', 'tax_number',
            'city', 'state', 'country', 'address_line_1', 'zip_code', 'contact_id', ]);
        $input['business_id'] = $this->businessId();
        $input['created_by'] = auth()->user()->id;

        $result = $this->contactUtil->createNewContact($input);
        if (empty($result['success'])) {
            return response()->json(['message' => $result['msg'] ?? __('messages.something_went_wrong')], 422);
        }

        return response()->json(['data' => $this->formatContact($result['data']->fresh())], 201);
    }

    /**
     * Pays a contact's dues at once (oldest invoices first), through the
     * portal's pay-contact-due form: sell dues for a customer, purchase dues
     * for a supplier.
     */
    public function payDue(Request $request, $id)
    {
        $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => 'required|string',
            'due_payment_type' => 'required|in:sell,purchase',
            'account_id' => 'nullable|integer',
            'note' => 'nullable|string|max:1000',
        ]);
        $this->requireAny([$request->input('due_payment_type') == 'sell' ? 'sell.payments' : 'purchase.payments']);
        $contact = Contact::where('business_id', $this->businessId())->whereIn('type', $this->viewableTypes())->findOrFail($id);

        $result = $this->portal($request, '/payments/pay-contact-due', [
            'contact_id' => $contact->id, 'amount' => $request->input('amount'), 'method' => $request->input('method'),
            'account_id' => $request->input('account_id'), 'note' => (string) $request->input('note', ''),
            'paid_on' => $this->formDate(), 'due_payment_type' => $request->input('due_payment_type'),
        ], fn ($sub) => app(\App\Http\Controllers\TransactionPaymentController::class)->postPayContactDue($sub));
        if (! $result['success']) {
            return $this->refused($result);
        }

        return $this->show($contact->id);
    }

    protected function viewableTypes()
    {
        $types = [];
        if (auth()->user()->can('customer.view')) {
            $types[] = 'customer';
        }
        if (auth()->user()->can('supplier.view')) {
            $types[] = 'supplier';
        }
        if (count($types) == 2) {
            $types[] = 'both';
        }

        return $types;
    }

    protected function formatContact($c)
    {
        return [
            'id' => $c->id,
            'type' => $c->type,
            'contact_id' => $c->contact_id,
            'name' => $c->name,
            'supplier_business_name' => $c->supplier_business_name,
            'mobile' => $c->mobile,
            'email' => $c->email,
            'tax_number' => $c->tax_number,
            'city' => $c->city,
            'state' => $c->state,
            'country' => $c->country,
            'address_line_1' => $c->address_line_1,
            'zip_code' => $c->zip_code,
            'balance' => (float) $c->balance,
            'created_at' => (string) $c->created_at,
        ];
    }
}
