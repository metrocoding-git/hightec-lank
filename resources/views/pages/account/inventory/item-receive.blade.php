@extends('layouts.app')
{{-- BUG FIX (Section 34): browser-tab title called @lang('academics.About') --
     the same leftover Academics-template placeholder found and fixed on many
     other pages across this project -- instead of naming this page. Reused
     the 'item_receive' key already used correctly elsewhere on this
     same page. --}}
@section('title')
    @lang('inventory.item_receive')
@endsection
@push('css')
    <style>
        /* ---- Modern refresh: cards, table, breadcrumb (Section 34) ----
                 BUG FIX: this page already used the sms-breadcrumb markup and
                 .white-box/#table_id markup, but never defined any CSS for them
                 anywhere in the Inventory module, so the banner and cards
                 rendered completely unstyled. Adding the same breadcrumb/card/
                 table CSS used across the rest of the app. ---- */
        .sms-breadcrumb {
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 2px 14px rgba(20, 20, 43, 0.06);
            border: 1px solid var(--border_color);
            padding: 18px 24px;
            position: relative;
            overflow: hidden;
        }

        .sms-breadcrumb::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            bottom: 0;
            width: 4px;
            background: linear-gradient(180deg, var(--gradient_1), var(--gradient_2));
        }

        .sms-breadcrumb .row {
            align-items: center;
        }

        .sms-breadcrumb h1 {
            font-size: 20px;
            font-weight: 700;
            margin: 0;
        }

        .sms-breadcrumb .bc-pages {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
        }

        .sms-breadcrumb .bc-pages a {
            font-size: 13px;
            font-weight: 500;
            color: #8a90a2;
            text-decoration: none;
            transition: color .15s ease;
        }

        .sms-breadcrumb .bc-pages a:hover {
            color: var(--gradient_1);
        }

        .sms-breadcrumb .bc-pages a:not(:last-child)::after {
            content: '\203A';
            margin: 0 8px;
            color: #c7cbd6;
            font-weight: 400;
        }

        .sms-breadcrumb .bc-pages a:last-child {
            color: var(--gradient_1);
            font-weight: 700;
            pointer-events: none;
        }

        .white-box {
            border-radius: 12px;
            box-shadow: 0 2px 14px rgba(20, 20, 43, 0.06);
            border: 1px solid var(--border_color);
        }

        .white-box .main-title h3,
        .white-box .main-title h4,
        .white-box .main-title h5 {
            font-weight: 700;
            position: relative;
            padding-bottom: 10px;
        }

        .white-box .main-title h3::after {
            content: '';
            position: absolute;
            left: 0;
            bottom: 0;
            width: 42px;
            height: 3px;
            border-radius: 3px;
            background: linear-gradient(90deg, var(--gradient_1), var(--gradient_2));
        }

        .primary_input_field,
        select.primary_select {
            border-radius: 8px !important;
            transition: border-color .15s ease, box-shadow .15s ease;
        }

        #table_id thead tr th {
            background: linear-gradient(90deg, var(--gradient_1) 0%, var(--gradient_2) 100%);
            color: #fff;
            font-weight: 600;
            white-space: nowrap;
            border: none;
        }

        #table_id tbody tr {
            transition: background-color .12s ease;
        }

        #table_id tbody tr:hover {
            background-color: rgba(0, 0, 0, 0.025);
        }

        #table_id tbody td {
            vertical-align: middle;
        }

        .text-muted {
            color: #9aa1ac !important;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            padding: 4px 14px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            border: none;
            color: #fff;
        }

        #productTable tbody tr {
            border-bottom: 1px solid #FFFFFF !important;
        }

        #productTable tbody tr td {
            min-width: 150px;
        }
    </style>
@endpush
@section('mainContent')
    @php
        // Button-level permission (Section 34).
        $canSaveItemReceive = Auth::user()->hasPermission('save-item-receive-data');
    @endphp
    <section class="sms-breadcrumb mb-20">
        <div class="container-fluid">
            <div class="row justify-content-between">
                <h1>@lang('inventory.item_receive')</h1>
                <div class="bc-pages">
                    <a href="{{ route('dashboard') }}">@lang('common.dashboard')</a>
                    <a href="#">@lang('inventory.item_receive')</a>
                </div>
            </div>
        </div>
    </section>
    <section class="admin-visitor-area">
        <div class="container-fluid p-0">
            {{-- @if (isset($editData))
                 {{ Form::open(['class' => 'form-horizontal', 'files' => true, 'route' => ['item-list-update', $editData->id], 'method' => 'PUT', 'enctype' => 'multipart/form-data']) }}
             @else
                 @if (userPermission('save-item-receive-data'))
                     {{ Form::open([
                         'class' => 'form-horizontal',
                         'files' => true,
                         'route' => 'save-item-receive-data',
                         'method' => 'POST',
                         'enctype' => 'multipart/form-data',
                         'id' => 'item-receive-form',
                     ]) }}
                 @endif
             @endif --}}
            <form class="form-horizontal" id="item-receive-form" method="POST"
                action="{{ route('save-item-receive-data') }}">
                @csrf

                <div class="row">

                    <div class="col-lg-3">
                        <div class="row">
                            <div class="col-lg-12">
                                <div class="white-box">
                                    <div class="main-title">
                                        <h3 class="mb-15">
                                            @if (isset($editData))
                                                @lang('common.edit_receive_details')
                                            @else
                                                @lang('inventory.receive_details')
                                            @endif

                                        </h3>
                                    </div>
                                    <div class="add-visitor">
                                        <div class="row">
                                            {{-- <div class="col-lg-12 mb-15">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="">@lang('inventory.expense_head')
                                                        <span class="text-danger"> *</span> </label>
                                                    <select
                                                        class="primary_select  form-control{{ $errors->has('expense_head_id') ? ' is-invalid' : '' }}"
                                                        name="expense_head_id" id="expense_head_id">
                                                        <option data-display="@lang('inventory.expense_head') *" value="">
                                                            @lang('common.select')</option>
                                                        @if (isset($expense_head))
                                                            @foreach ($expense_head as $key => $value)
                                                                <option value="{{ $value->id }}">{{ $value->head }}
                                                                </option>
                                                            @endforeach
                                                        @endif
                                                    </select>
                                                    <div class="text-danger" id="expenseError"></div>

                                                    @if ($errors->has('expense_head_id'))
                                                        <span class="text-danger invalid-select" role="alert">
                                                            {{ $errors->first('expense_head_id') }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div> --}}
                                            <div class="col-lg-12 mb-15">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="">@lang('inventory.supplier')
                                                        <span class="text-danger"> *</span> </label>
                                                    <select
                                                        class="primary_select  form-control{{ $errors->has('supplier_id') ? ' is-invalid' : '' }}"
                                                        name="supplier_id" id="supplier_id">
                                                        <option data-display=" @lang('inventory.select_supplier') *" value="">
                                                            @lang('common.select')</option>
                                                        @if (isset($suppliers))
                                                            @foreach ($suppliers as $key => $value)
                                                                <option value="{{ $value->id }}"
                                                                    @if (isset($editData)) @if ($editData->category_name == $value->id)
                                                    @lang('inventory.selected') @endif
                                                                    @endif
                                                                    >{{ $value->company_name }}</option>
                                                            @endforeach
                                                        @endif
                                                    </select>
                                                    <div class="text-danger" id="supplierError"></div>

                                                    @if ($errors->has('supplier_id'))
                                                        <span class="text-danger invalid-select" role="alert">
                                                            {{ $errors->first('supplier_id') }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>

                                            <div class="col-lg-12 mb-15">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="">@lang('inventory.store_warehouse')
                                                        <span class="text-danger"> *</span> </label>
                                                    <select
                                                        class="primary_select  form-control{{ $errors->has('store_id') ? ' is-invalid' : '' }}"
                                                        name="store_id" id="store_id">
                                                        <option data-display="@lang('inventory.select_store_warehouse') *" value="">
                                                            @lang('common.select')</option>
                                                        @if (isset($branches))
                                                            @foreach ($branches as $key => $value)
                                                                <option value="{{ $value->id }}"
                                                                    @if (isset($editData)) @if ($editData->category_name == $value->id)
                                                        @lang('inventory.selected') @endif
                                                                    @endif
                                                                    >{{ $value->name }}</option>
                                                            @endforeach
                                                        @endif
                                                    </select>
                                                    <div class="text-danger" id="storeError"></div>

                                                    @if ($errors->has('store_id'))
                                                        <span class="text-danger invalid-select" role="alert">
                                                            {{ $errors->first('store_id') }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>

                                            <div class="col-lg-12 mb-15">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="">@lang('inventory.reference_no')
                                                        <span></span> </label>
                                                    <input
                                                        class="primary_input_field form-control{{ $errors->has('reference_no') ? ' is-invalid' : '' }}"
                                                        type="text" name="reference_no" autocomplete="off"
                                                        value="{{ isset($editData) ? $editData->reference_no : '' }}">


                                                    @if ($errors->has('reference_no'))
                                                        <span class="text-danger">
                                                            {{ $errors->first('reference_no') }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>

                                            <div class="col-lg-12 mb-15">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="">@lang('inventory.receive_date')
                                                        <span></span> </label>
                                                    <div class="primary_datepicker_input">
                                                        <div class="no-gutters input-right-icon">
                                                            <div class="col">
                                                                <div class="">
                                                                    <input
                                                                        class="primary_input_field primary_input_field date form-control"
                                                                        id="receive_date" type="date" name="receive_date"
                                                                        value="{{ old('receive_date', isset($editData) ? date('Y-m-d', strtotime($editData->receive_date)) : date('Y-m-d')) }}"
                                                                        autocomplete="off">
                                                                </div>
                                                            </div>
                                                            {{-- <button class="btn-date" data-id="#receive_date"
                                                                type="button">
                                                                <label class="m-0 p-0" for="receive_date">
                                                                    <i class="ti-calendar" id="start-date-icon"></i>
                                                                </label>
                                                            </button> --}}
                                                        </div>
                                                    </div>
                                                    <span class="text-danger">{{ $errors->first('receive_date') }}</span>
                                                </div>
                                            </div>

                                            <div class="col-lg-12 mb-20">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="">@lang('common.description')
                                                        <span></span> </label>
                                                    <textarea class="primary_input_field form-control" cols="0" rows="4" name="description" id="description">{{ isset($editData) ? $editData->description : '' }}</textarea>

                                                </div>
                                            </div>

                                            {{-- Payment Method Field --}}
                                            <div class="col-lg-12 mb-15">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="">Payment Method
                                                        <span class="text-danger"> *</span> </label>
                                                    <select
                                                        class="primary_select  form-control{{ $errors->has('payment_method') ? ' is-invalid' : '' }}"
                                                        name="payment_method" id="item_receive_payment_method">
                                                        <option data-display="Payment Method*" value="">
                                                            Payment Method*</option>
                                                        <option value="Cash">Cash</option>
                                                        <option value="Invoice">Invoice</option>
                                                        <option value="Bank Transfer">Bank Transfer</option>
                                                    </select>
                                                    <div class="text-danger" id="paymentError"></div>

                                                    @if ($errors->has('payment_method'))
                                                        <span class="text-danger invalid-select" role="alert">
                                                            {{ $errors->first('payment_method') }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>

                                            {{-- Bank Transfer Fields --}}
                                            <div class="col-lg-12 mb-15 d-none" id="bankPaymentAmountField">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="bank_payment_amount">Bank
                                                        Payment Amount
                                                        <span class="text-danger"> *</span> </label>
                                                    <input class="primary_input_field form-control" type="number"
                                                        step="0.01" name="bank_payment_amount"
                                                        id="bank_payment_amount" autocomplete="off"
                                                        value="{{ isset($editData) ? $editData->bank_payment_amount : '' }}">
                                                    @if ($errors->has('bank_payment_amount'))
                                                        <span class="text-danger">
                                                            {{ $errors->first('bank_payment_amount') }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>

                                            <div class="col-lg-12 mb-15 d-none" id="bankPaymentDateField">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="bank_payment_date">Bank
                                                        Payment Date
                                                        <span class="text-danger"> *</span> </label>
                                                    <div class="primary_datepicker_input">
                                                        <div class="no-gutters input-right-icon">
                                                            <div class="col">
                                                                <div class="">
                                                                    <input
                                                                        class="primary_input_field primary_input_field date form-control"
                                                                        id="bank_payment_date" type="date"
                                                                        name="bank_payment_date"
                                                                        value="{{ isset($editData) ? date('m/d/Y', strtotime($editData->bank_payment_date)) : date('m/d/Y') }}"
                                                                        autocomplete="off">
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <span
                                                        class="text-danger">{{ $errors->first('bank_payment_date') }}</span>
                                                </div>
                                            </div>

                                            <div class="col-lg-12 mb-15 d-none" id="bankPaymentDocumentField">
                                                <div class="primary_input">
                                                    <label class="primary_input_label" for="bank_payment_document">Bank
                                                        Payment Document
                                                        <span></span> </label>
                                                    <input class="primary_input_field form-control" type="file"
                                                        name="bank_payment_document" id="bank_payment_document">
                                                    @if ($errors->has('bank_payment_document'))
                                                        <span class="text-danger">
                                                            {{ $errors->first('bank_payment_document') }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>

                                        </div>

                                    </div>
                                </div>

                            </div>
                        </div>
                    </div>

                    <div class="col-lg-9">
                        <div class="white-box">
                            <div class="row xm_3 aling-tiems-center">
                                <div class="col-lg-4 no-gutters col-6 xs_mt_0">
                                    <div class="main-title">
                                        <h3 class="mb-15">@lang('inventory.item_receive')</h3>
                                    </div>
                                </div>

                                {{-- <div class="offset-lg-6 col-lg-2 col-6 text-right col-md-6 col-5">
                                    <button type="button" class="primary-btn small fix-gr-bg" id="addRowBtn">
                                        <span class="ti-plus pr-2"></span>
                                        @lang('common.add')
                                    </button>
                                </div> --}}
                            </div>

                            <div class="row">
                                <div class="col-lg-12">
                                    <div class="white-box">

                                        <div>
                                            <table class="table  table-bordered school-table-style" id="productTable"
                                                style="width:100%; table-layout:fixed;">

                                                <thead>
                                                    <tr>
                                                        <th style="width:35%;">@lang('inventory.product_name')*</th>
                                                        <th style="width:15%;">@lang('inventory.unit_price')*</th>
                                                        <th style="width:15%;">@lang('inventory.quantity')*</th>
                                                        <th style="width:20%;">@lang('inventory.sub_total')</th>

                                                        {{-- <th style="width:8%;" class="text-center">@lang('common.action')</th> --}}
                                                    </tr>
                                                </thead>

                                                <tbody>
                                                    <tr id="row1" class="0">
                                                        <td class="border-top-0">
                                                            <input type="hidden" name="url" id="url"
                                                                value="{{ URL::to('/') }}">
                                                            <div class="primary_input">
                                                                <select class="primary_select  form-control"
                                                                    name="item_id[]" id="productName1">
                                                                    <option value="">@lang('common.select')*</option>
                                                                    @foreach ($items as $key => $value)
                                                                        <option value="{{ $value->id }}">
                                                                            {{ $value->category->name }} -
                                                                            {{ $value->item_name }}</option>
                                                                    @endforeach
                                                                </select>

                                                            </div>
                                                        </td>

                                                        <td class="border-top-0">
                                                            <div class="primary_input">
                                                                <input oninput="numberCheckWithDot(this)"
                                                                    class="primary_input_field form-control"
                                                                    type="text" step="0.1" id="unit_price1"
                                                                    name="unit_price[]" autocomplete="off" value=""
                                                                    onkeyup="getTotalByPrice(1)">
                                                            </div>
                                                        </td>
                                                        <td class="border-top-0">
                                                            <div class="primary_input">
                                                                <input oninput="numberCheckWithDot(this)"
                                                                    class="primary_input_field form-control"
                                                                    type="text" id="quantity1" name="quantity[]"
                                                                    autocomplete="off" onkeyup="getTotal(1);"
                                                                    value="">
                                                            </div>
                                                        </td>
                                                        <td class="border-top-0">
                                                            <div class="primary_input">
                                                                <input oninput="numberCheckWithDot(this)"
                                                                    class="primary_input_field form-control"
                                                                    type="text" name="total[]" id="total1"
                                                                    autocomplete="off" value="0.00">
                                                            </div>
                                                            <input type="hidden" name="totalValue[]" id="totalValue1"
                                                                autocomplete="off" class="form-control" />
                                                        </td>



                                                    </tr>
                                                </tbody>
                                                <tfoot>
                                                    <tr class="align-middle text-center">
                                                        <th class="border-top-0 text-center align-middle" colspan="2"
                                                            style="vertical-align: middle; text-align: center;">
                                                            @lang('inventory.total')
                                                        </th>
                                                        <th class="border-top-0">
                                                            <input type="text" class="primary_input_field form-control"
                                                                readonly="" id="subTotalQuantity"
                                                                name="subTotalQuantity" placeholder="0.00" />

                                                            <input type="hidden" class="form-control"
                                                                id="subTotalQuantityValue" name="subTotalQuantityValue" />

                                                        </th>

                                                        <th class="border-top-0">
                                                            <input type="number"
                                                                class="primary_input_field form-control{{ $errors->has('subTotal') ? ' is-invalid' : '' }}"
                                                                id="subTotal" name="subTotal" placeholder="0.00"
                                                                readonly="" />

                                                            <input type="hidden" class="form-control" id="subTotalValue"
                                                                name="subTotalValue" />
                                                            @if ($errors->has('subTotal'))
                                                                <span class="text-danger">
                                                                    {{ $errors->first('subTotal') }}
                                                                </span>
                                                            @endif
                                                        </th>
                                                        {{-- <th class="border-top-0"></th> --}}
                                                    </tr>
                                                </tfoot>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>


                        </div>

                        <div class="white-box mt-10">

                            <div class="d-none">
                                <div class="primary_input" style="display: none;">
                                    <input type="checkbox" id="full_paid"
                                        class="common-checkbox form-control{{ $errors->has('full_paid') ? ' is-invalid' : '' }}"
                                        name="full_paid" value="1" checked>
                                    <label for="full_paid">@lang('inventory.full_paid')</label>
                                </div>
                                <div class="primary_input md_mb_20">
                                    <label class="primary_input_label" for="">@lang('inventory.total_paid')</label>
                                    <input class="primary_input_field" type="number" step="any" min="0" value="0"
                                        name="totalPaid" id="totalPaid" onkeyup="paidAmount();">
                                    <input type="hidden" id="totalPaidValue" name="totalPaidValue">
                                </div>
                                <div class="primary_input md_mb_20">
                                    <label class="primary_input_label" for="">@lang('inventory.total_due')</label>
                                    <input class="primary_input_field" type="text" value="0.00" id="totalDue"
                                        readonly>
                                    <input type="hidden" id="totalDueValue" name="totalDueValue">
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-12 ">
                                    @if ($canSaveItemReceive)
                                        <button class="primary-btn fix-gr-bg w-100" data-toggle="tooltip">
                                            <span class="ti-check"></span>
                                            @lang('inventory.receive')
                                        </button>
                                    @endif
                                </div>
                            </div>


                        </div>

                    </div>
                </div>
            </form>
        </div>
    </section>

    @php
        $branchCount = isset($branches) ? count($branches) : 0;
        $singleBranchId = $branchCount === 1 && isset($branches) ? $branches->first()->id : null;
    @endphp
    <script>
        $(document).ready(function() {
            console.log('ready');
            let rowCount = 0; // initialize as needed

            // Auto-select branch if only one is available
            const branchCount = {{ $branchCount }};
            const singleBranchId = {{ Js::from($singleBranchId) }};

            if (branchCount === 1 && singleBranchId) {
                $('#store_id').val(singleBranchId);
                if ($.fn.niceSelect) {
                    $('#store_id').niceSelect('update');
                }
                $('#store_id').trigger('change'); // Trigger change event for any listeners
            }

            function addRow() {
                rowCount++;

                let newRow = `
    <tr id="row${rowCount}" class="0">
        <td class="border-top-0">
            <input type="hidden" name="url" id="url" value="{{ URL::to('/') }}">
            <div class="primary_input">
                <select class="primary_select  form-control" name="item_id[]" id="productName${rowCount}">
                        <option value="">@lang('common.select')*</option>
                        @foreach ($items as $key => $value)
                            <option value="{{ $value->id }}">{{ $value->category->name }} - {{ $value->item_name }}</option>
                        @endforeach
                </select>

            </div>
        </td>

        <td class="border-top-0">
            <div class="primary_input">
                <input oninput="numberCheckWithDot(this)" class="primary_input_field form-control"
                       type="text" step="0.1" id="unit_price${rowCount}" name="unit_price[]"
                       autocomplete="off" value="" onkeyup="getTotalByPrice(${rowCount})">
            </div>
        </td>
        <td class="border-top-0">
            <div class="primary_input">
                <input oninput="numberCheckWithDot(this)" class="primary_input_field form-control"
                       type="text" id="quantity${rowCount}" name="quantity[]" autocomplete="off"
                       onkeyup="getTotal(${rowCount});" value="">
            </div>
        </td>
        <td class="border-top-0">
            <div class="primary_input">
                <input oninput="numberCheckWithDot(this)" class="primary_input_field form-control"
                       type="text" name="total[]" id="total${rowCount}" autocomplete="off" value="0.00">
            </div>
            <input type="hidden" name="totalValue[]" id="totalValue${rowCount}" autocomplete="off" class="form-control" />
        </td>



    </tr>`;

                // <td class="text-center align-middle p-1">
                //         <button type="button" class="btn btn-danger btn-sm" onclick="removeRow(${rowCount})">
                //             <i class="ti-trash"></i>
                //         </button>
                //     </td>
                $('tbody').append(newRow);
            }

            $('#addRowBtn').on('click', function() {
                addRow();
            });

            // Add one row on initial load
            // addRow();
        });

        // Remove row function
        function removeRow(rowNum) {
            $('#row' + rowNum).remove();
        }



        // Update total for a row
        function getTotalByPrice(row) {
            const price = parseFloat($("#unit_price" + row).val()) || 0;
            const qty = parseFloat($("#quantity" + row).val()) || 0;
            const total = price * qty;

            $("#total" + row).val(total.toFixed(2));
            $("#totalValue" + row).val(total.toFixed(2));

            calculateGrandTotal();
        }

        function getTotal(row) {
            getTotalByPrice(row); // Same calculation works for quantity change
        }

        // Calculate subtotal & grand total
        function calculateGrandTotal() {
            let totalQty = 0,
                totalPrice = 0;

            $("input[name='quantity[]']").each(function() {
                totalQty += parseFloat($(this).val()) || 0;
            });

            $("input[name='total[]']").each(function() {
                totalPrice += parseFloat($(this).val()) || 0;
            });

            $("#subTotalQuantity").val(totalQty);
            $("#subTotalQuantityValue").val(totalQty);
            $("#subTotal").val(totalPrice.toFixed(2));
            $("#subTotalValue").val(totalPrice.toFixed(2));

            updateDue();
        }

        // Paid/Due calculations
        function updateDue() {
            const total = parseFloat($("#subTotal").val()) || 0;
            const paid = parseFloat($("#totalPaid").val()) || 0;
            const due = total - paid;
            $("#totalDue").val(due.toFixed(2));
            $("#totalDueValue").val(due.toFixed(2));
        }

        function paidAmount() {
            updateDue();
        }

        // Full paid checkbox
        $("#full_paid").on("change", function() {
            if ($(this).is(":checked")) {
                $("#totalPaid").val($("#subTotal").val());
            } else {
                $("#totalPaid").val(0);
            }
            updateDue();
        });

        // Initial row total calculation
        $(document).ready(function() {
            toastr.options.timeOut = 5000; // Set toastr alerts to show for 5 seconds
            calculateGrandTotal();

            // Handle payment method change using event delegation
            $(document).on('change', '#item_receive_payment_method', function() {
                const selectedMethod = $(this).val();
                console.log('Payment method changed to:', selectedMethod); // Debugging line

                // Hide all conditional fields first
                $('#invoiceNumberField').addClass('d-none');
                $('#bankPaymentAmountField').addClass('d-none');
                $('#bankPaymentDateField').addClass('d-none');
                $('#bankPaymentDocumentField').addClass('d-none');
                $('#itemReceivebankAccount').addClass('d-none');

                // Clear required attributes when hidden
                $('#invoice_number').removeAttr('required');
                $('#bank_payment_amount').removeAttr('required');
                $('#bank_payment_date').removeAttr('required');

                // Show fields based on selected method
                if (selectedMethod === 'Bank Transfer') {
                    $('#bankPaymentAmountField').removeClass('d-none');
                    $('#bankPaymentDateField').removeClass('d-none');
                    $('#bankPaymentDocumentField').removeClass('d-none');
                    $('#itemReceivebankAccount').removeClass('d-none');
                    $('#bank_payment_amount').attr('required', 'required');
                    $('#bank_payment_date').attr('required', 'required');
                }
            });

            // Trigger change on load to set initial state
            $('#item_receive_payment_method').trigger('change');
            // Also update the payment method niceSelect on load
            if ($.fn.niceSelect) {
                $('#item_receive_payment_method').niceSelect('update');
            }
        });

        $('#item-receive-form').on('submit', function(e) {
            e.preventDefault(); // prevent normal form submit

            // Frontend validation
            let isValid = true;
            $('.error-message').hide(); // Hide all error messages
            $('.is-invalid').removeClass('is-invalid'); // Remove invalid class

            if (!$('#supplier_id').val()) {
                $('#supplierError').show();
                $('#supplier_id').addClass('is-invalid');
                isValid = false;
            }
            if (!$('#store_id').val()) {
                $('#storeError').show();
                $('#store_id').addClass('is-invalid');
                isValid = false;
            }
            if (!$('#item_receive_payment_method').val()) {
                $('#paymentError').show();
                $('#item_receive_payment_method').addClass('is-invalid');
                isValid = false;
            }

            const selectedMethod = $('#item_receive_payment_method').val();
            if (selectedMethod === 'Bank Transfer') {
                const bankPaymentAmount = parseFloat($('#bank_payment_amount').val()) || 0;
                const subTotal = parseFloat($('#subTotal').val()) || 0;

                if (!$('#bank_payment_amount').val()) {
                    $('#bankAmountError').show();
                    $('#bank_payment_amount').addClass('is-invalid');
                    isValid = false;
                } else if (bankPaymentAmount < subTotal) {
                    $('#bankAmountError').text("Bank Payment Amount must be greater than the Item Receive Total!")
                        .show();
                    $('#bank_payment_amount').addClass('is-invalid');
                    isValid = false;
                }

                if (!$('#bank_payment_date').val()) {
                    $('#bankDateError').show();
                    $('#bank_payment_date').addClass('is-invalid');
                    isValid = false;
                }
            }

            // Validate item rows
            let hasValidRow = false;
            $('tbody tr').each(function(index) {
                const row = index + 1;
                const itemSelect = $(`#productName${row}`);
                const unitPrice = $(`#unit_price${row}`);
                const quantity = $(`#quantity${row}`);

                if (itemSelect.val() && unitPrice.val() && quantity.val()) {
                    hasValidRow = true;
                }

                if (!itemSelect.val()) {
                    $(`#itemError${row}`).show();
                    itemSelect.addClass('is-invalid');
                    isValid = false;
                }

                if (!unitPrice.val()) {
                    $(`#priceError${row}`).show();
                    unitPrice.addClass('is-invalid');
                    isValid = false;
                }

                if (!quantity.val()) {
                    $(`#quantityError${row}`).show();
                    quantity.addClass('is-invalid');
                    isValid = false;
                }
            });

            if (!hasValidRow) {
                toastr.error("Please add at least one valid item row!", 'Validation Error');
                isValid = false;
            }

            if (!isValid) {
                return; // Prevent form submission if frontend validation fails
            }

            let formData = new FormData($(this)[0]); // Use FormData for file uploads

            $.ajax({
                url: '{{ route('save-item-receive-data') }}',
                type: 'POST',
                data: formData,
                processData: false, // Important for FormData
                contentType: false, // Important for FormData
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                },
                success: function(response) {
                    if (response.success) {
                        toastr.success(response.message, 'Success');
                        setTimeout(function() {
                            window.location.href = '{{ route('item-receive-list') }}';
                        }, 2000);
                    } else {
                        toastr.error(response.message, 'Error');
                    }
                },
                error: function(xhr) {
                    console.error('AJAX Error Status:', xhr.status);
                    console.error('AJAX Error Response Text:', xhr.responseText);
                    console.error('Full AJAX Error Object:', xhr);
                    let errors = xhr.responseJSON ? xhr.responseJSON.errors : null;
                    if (errors) {
                        $.each(errors, function(key, value) {
                            toastr.error(value[0], 'Validation Error');
                        });
                    } else {
                        toastr.error('An error occurred while processing your request.', 'Error');
                    }
                }
            });
        });
    </script>
@endsection
@include('components.partials.date_picker_css_js')
