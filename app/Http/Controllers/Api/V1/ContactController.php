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
        $data['credit_limit'] = $contact->credit_limit === null ? null : (float) $contact->credit_limit;
        $data['can_edit'] = collect($contact->type == 'both' ? ['customer', 'supplier'] : [$contact->type])
            ->contains(fn ($type) => auth()->user()->can($type.'.update'));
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
        // the portal's form builds the name from its parts, so it needs one to show
        $input['first_name'] = $input['name'] ?? null;
        $input['business_id'] = $this->businessId();
        $input['created_by'] = auth()->user()->id;

        $result = $this->contactUtil->createNewContact($input);
        if (empty($result['success'])) {
            return response()->json(['message' => $result['msg'] ?? __('messages.something_went_wrong')], 422);
        }

        return response()->json(['data' => $this->formatContact($result['data']->fresh())], 201);
    }

    /**
     * Changes a contact through the portal's form. That form clears what it
     * is not sent for some fields, so those go back as they are.
     */
    public function update(Request $request, $id)
    {
        $contact = Contact::where('business_id', $this->businessId())->whereIn('type', $this->viewableTypes())->findOrFail($id);
        $request->validate([
            'name' => 'required_without:supplier_business_name|nullable|string|max:191',
            'supplier_business_name' => 'nullable|string|max:191',
            'mobile' => 'required|string|max:191',
            'email' => 'nullable|email|max:191',
            'credit_limit' => 'nullable|numeric|min:0',
        ]);

        $form = $request->only(['supplier_business_name', 'mobile', 'email', 'tax_number', 'city', 'state', 'country', 'address_line_1', 'zip_code']);
        $name = trim((string) $request->input('name'));
        $form += $name === trim((string) $contact->name) && ! empty($contact->first_name)
            ? $contact->only(['prefix', 'first_name', 'middle_name', 'last_name'])
            : ['prefix' => null, 'first_name' => $name, 'middle_name' => null, 'last_name' => null];
        $credit = $request->has('credit_limit') ? $request->input('credit_limit') : $contact->credit_limit;
        $form['credit_limit'] = $credit === null ? '' : (float) $credit;
        $form['is_export'] = $contact->is_export;
        $form['opening_balance'] = $this->openingBalanceDue($contact->id);

        $result = $this->portal($request, '/contacts/'.$contact->id, $form,
            fn ($sub) => app(\App\Http\Controllers\ContactController::class)->update($sub, $contact->id), true);
        if (! $result['success']) {
            return $this->refused($result);
        }

        return $this->show($contact->id);
    }

    /** What is left of the opening balance: the portal's form shows this and adds what was paid of it. */
    private function openingBalanceDue($contact_id): float
    {
        $t = \App\Transaction::where('business_id', $this->businessId())->where('contact_id', $contact_id)->where('type', 'opening_balance')->first();

        return $t ? (float) $t->final_total - (float) app(\App\Utils\TransactionUtil::class)->getTotalAmountPaid($t->id) : 0.0;
    }

    /** The contact's ledger between two dates, from the portal's own ledger. */
    public function ledger(Request $request, $id)
    {
        $contact = Contact::where('business_id', $this->businessId())->whereIn('type', $this->viewableTypes())->findOrFail($id);
        $request->validate(['start_date' => 'required|date_format:Y-m-d', 'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'location_id' => 'nullable|integer', ]);
        if ($request->filled('location_id')) {
            $this->assertLocation($request->input('location_id'));
        }
        $ledger = app(\App\Utils\TransactionUtil::class)->getLedgerDetails($contact->id, $request->input('start_date'), $request->input('end_date'),
            'format_1', $request->input('location_id'));

        $balance = 0;
        $rows = [];
        foreach ($ledger['ledger'] as $i => $line) {
            $debit = (float) ($line['debit'] ?: 0);
            $credit = (float) ($line['credit'] ?: 0);
            // money taken from an advance was counted when the advance was paid
            if (($line['payment_method_key'] ?? '') != 'advance') {
                $balance += $debit - $credit;
            }
            $rows[] = [
                'date' => (string) $line['date'],
                'kind' => $i == 0 ? 'opening' : ($line['transaction_type'] ?? 'payment'),
                'type' => $line['type'],
                'ref_no' => $line['ref_no'],
                'location' => $line['location'],
                'method' => $line['payment_method'],
                'debit' => $debit,
                'credit' => $credit,
                'balance' => round($balance, 4),
                'note' => trim(html_entity_decode(strip_tags(str_replace('<small>', ' ', (string) $line['others'])))),
                'transaction_id' => $line['transaction_id'] ?? null,
            ];
        }

        return response()->json(['data' => [
            'rows' => $rows,
            'beginning_balance' => (float) $ledger['beginning_balance'],
            'total_invoice' => (float) $ledger['total_invoice'],
            'total_purchase' => (float) $ledger['total_purchase'],
            'total_paid' => (float) $ledger['total_paid'],
            'ledger_discount' => (float) $ledger['ledger_discount'],
            'balance_due' => (float) $ledger['balance_due'],
        ]]);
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
