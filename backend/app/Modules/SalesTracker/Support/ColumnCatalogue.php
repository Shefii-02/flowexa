<?php

namespace App\Modules\SalesTracker\Support;

/**
 * The columns a Sales Tracker template can be built from: the 16 preset columns every template starts from, plus an industry pack of extras
 * (Real estate, Travels, …). A column is {key,label,type,options?,required,total,dup_key,computed,preset}. Computed columns are filled by the
 * server and can never be typed into. The sheet's Status (Lead / Converted / Lost) is a system field on the entry itself, not a template column.
 */
class ColumnCatalogue
{
    private static function col(string $key, string $label, string $type, array $o = []): array
    {
        return array_merge(['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'total' => 'none', 'dup_key' => false, 'computed' => false, 'preset' => true], $o);
    }

    /** @return array<int,array> the 16 preset columns, in sheet order */
    public static function presets(): array
    {
        return [
            self::col('no', 'No.', 'serial', ['computed' => true]),
            self::col('date', 'Date', 'date', ['required' => true]),
            self::col('name', 'Customer name', 'text', ['required' => true, 'dup_key' => true]),
            self::col('mobile', 'Mobile no.', 'phone', ['required' => true]),
            self::col('product', 'Product / Course', 'text', ['required' => true, 'dup_key' => true]),
            self::col('original_cost', 'Original cost', 'money', ['total' => 'sum', 'dup_key' => true]),
            self::col('paid', 'Amount paid', 'money', ['total' => 'sum']),
            self::col('payment_type', 'Payment type', 'select', ['options' => ['Advance', 'Part', 'Full']]),
            self::col('payment_mode', 'Payment mode', 'select', ['options' => ['Cash', 'UPI', 'Card', 'Bank transfer', 'Cheque']]),
            self::col('payment_method', 'Payment method', 'select', ['options' => ['On time', 'Installment']]),
            self::col('balance', 'Balance amount', 'money', ['computed' => true, 'total' => 'sum']),
            self::col('next_amount', 'Next installment amount', 'money'),
            self::col('next_date', 'Next payment date', 'date'),
            self::col('total_due', 'Total due', 'money', ['computed' => true]),
            self::col('incentive', 'Incentive', 'money', ['computed' => true, 'total' => 'sum']),
            self::col('target_reduced', 'Target reduced', 'money', ['computed' => true, 'total' => 'sum']),
        ];
    }

    private static function x(string $key, string $label, string $type = 'text', array $o = []): array
    {
        return self::col($key, $label, $type, $o + ['preset' => false, 'total' => in_array($type, ['money', 'number'], true) ? 'sum' : 'none']);
    }

    /** @return array<string,array{label:string,columns:array}> industry => extra columns offered (and pre-ticked) for that business */
    public static function industries(): array
    {
        return [
            'real_estate' => ['label' => 'Real estate', 'columns' => [
                self::x('project', 'Project / Property'), self::x('unit_no', 'Unit no.'), self::x('location', 'Location'), self::x('booking_amount', 'Booking amount', 'money'),
                self::x('agreement_value', 'Agreement value', 'money'), self::x('site_visit_date', 'Site visit date', 'date'), self::x('channel_partner', 'Channel partner / Broker'),
                self::x('registration_status', 'Registration status', 'select', ['options' => ['Pending', 'In progress', 'Registered']]),
            ]],
            'travels' => ['label' => 'Travels', 'columns' => [
                self::x('destination', 'Destination'), self::x('package', 'Package'), self::x('travel_date', 'Travel date', 'date'), self::x('travellers', 'No. of travellers', 'number'),
                self::x('booking_ref', 'Booking reference'), self::x('supplier_cost', 'Supplier cost', 'money'), self::x('margin', 'Margin', 'money'),
                self::x('visa_status', 'Visa / ID status', 'select', ['options' => ['Not needed', 'Pending', 'Approved']]),
            ]],
            'edu_tech' => ['label' => 'Edu tech', 'columns' => [
                self::x('course', 'Course'), self::x('batch', 'Batch'), self::x('enrollment_date', 'Enrollment date', 'date'),
                self::x('study_mode', 'Mode', 'select', ['options' => ['Online', 'Offline', 'Hybrid']]), self::x('counsellor', 'Counsellor'), self::x('admission_no', 'Admission no.'), self::x('fee_plan', 'Fee plan'),
            ]],
            'health_clinic' => ['label' => 'Health clinic', 'columns' => [
                self::x('treatment', 'Treatment / Service'), self::x('doctor', 'Doctor'), self::x('appointment_date', 'Appointment date', 'date'), self::x('patient_id', 'Patient ID'),
                self::x('visit_type', 'Visit type', 'select', ['options' => ['New', 'Follow-up', 'Procedure']]), self::x('care_package', 'Package / Insurance'),
            ]],
            'ecommerce' => ['label' => 'E-commerce', 'columns' => [
                self::x('order_no', 'Order no.'), self::x('sku', 'SKU'), self::x('quantity', 'Quantity', 'number'), self::x('discount', 'Discount', 'money'),
                self::x('shipping', 'Shipping charge', 'money'), self::x('delivery_status', 'Delivery status', 'select', ['options' => ['Pending', 'Shipped', 'Delivered', 'Returned']]),
                self::x('refund', 'Return / Refund', 'money'),
            ]],
            'construction' => ['label' => 'Construction & infrastructure', 'columns' => [
                self::x('site', 'Project / Site'), self::x('work_type', 'Work type'), self::x('quote_no', 'Quote no.'), self::x('contract_value', 'Contract value', 'money'),
                self::x('milestone', 'Milestone / Stage'), self::x('material_cost', 'Material cost', 'money'), self::x('gst_amount', 'GST', 'money'),
            ]],
            'marketing' => ['label' => 'Marketing companies', 'columns' => [
                self::x('service', 'Service'), self::x('client_campaign', 'Client / Campaign'), self::x('retainer_period', 'Retainer period'), self::x('platform', 'Platform'),
                self::x('deliverables', 'Deliverables'), self::x('renewal_date', 'Renewal date', 'date'),
            ]],
        ];
    }

    /** Every known column (presets + every industry extra), keyed by column key. */
    public static function all(): array
    {
        $out = [];
        foreach (self::presets() as $c) { $out[$c['key']] = $c; }
        foreach (self::industries() as $pack) { foreach ($pack['columns'] as $c) { $out[$c['key']] = $c; } }
        return $out;
    }
}
