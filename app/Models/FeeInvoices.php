<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeInvoices extends Model
{
    //
    protected $table = 'fee_invoices';
    protected $fillable = [
        'branch_id',
        'student_id',
        'total_amount',
        'paid_amount',
        // Was missing, so every invoice created with ::create([... 'due_amount' => x])
        // was saved with due 0 (column default) even when money was still owed.
        'due_amount',
        'create_user_id',
        'create_date',
        'due_date',
        'payment_status',
        'payment_method',
        'payment_file',
        'bank_paid_amount', // Added for mass assignment
        'bank_paid_date',
        'invoice_type',   // Added for mass assignment
        'paid_date',
        'invoice_number',
        'main_invoice_number',
        'create_user_id',
        'notes',
        'student_category_id'

    ];

    protected $casts = [
        'create_date' => 'date',
        'due_date' => 'date',
        'single_invoice' => 'boolean',
        'clone_amount' => 'boolean',
    ];



    // Relationships
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id', 'id');
    }
    // Fee_invoices.php
    public function invoice_item()
    {
        return $this->hasMany(InvoiceItem::class, 'invoice_id', 'id');
    }

    public function payments()
    {
        return $this->hasMany(InvoicesPayments::class, 'invoice_id', 'id');
    }

    /**
     * "invoice list cant be return if has any ... invoice payment" — an
     * invoice can only be returned when it has no payments made with the
     * "Invoice" payment method, or every such payment has already been
     * refunded. True = something still blocks the return.
     */
    public static function hasOpenInvoiceMethodPayment(int $invoiceId): bool
    {
        return InvoicesPayments::where('invoice_id', $invoiceId)
            ->where('payment_method', 'Invoice')
            ->where('amount', '>', 0)
            ->where(function ($q) {
                $q->whereNull('payment_status')
                    ->orWhere('payment_status', '!=', 'refunded');
            })
            ->exists();
    }

    public function paidCourses()
    {
        return $this->hasOne(PaidCourse::class, 'invoice_id');
    }

    public function createUser()
    {
        return $this->belongsTo(User::class, 'create_user_id');
    }

    public function studentCategory()
    {
        return $this->belongsTo(StudentCategory::class);
    }
    public function foodPayment()
    {
        return $this->hasOne(\App\Models\FoodPayment::class, 'invoice_id');
    }
}
