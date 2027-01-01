<!doctype html>
<html><head><meta charset="utf-8"><title>{{ $number }}</title>
<style>
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #111827; }
  h1 { font-size: 22px; margin: 0; color: #03045e; letter-spacing: 1px; }
  h2 { font-size: 11px; margin: 18px 0 5px; color: #03045e; border-bottom: 2px solid #90e0ef; padding-bottom: 3px; }
  .muted { color: #6b7280; font-size: 9px; }
  table { width: 100%; border-collapse: collapse; }
  th { background: #03045e; color: #fff; text-align: left; padding: 5px 6px; font-size: 9px; }
  td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
  .r { text-align: right; } .box td { border: 0; padding: 0; }
  .party { width: 50%; vertical-align: top; padding-right: 12px; }
  .lbl { font-size: 8px; color: #6b7280; text-transform: uppercase; letter-spacing: .5px; margin-bottom: 2px; }
  .tot td { border: 0; padding: 3px 6px; } .grand td { font-weight: bold; font-size: 12px; border-top: 2px solid #03045e; }
  .two td { width: 50%; border: 0; padding: 0 8px 0 0; vertical-align: top; }
  .chip { display: inline-block; background: #eef7fb; border-radius: 3px; padding: 2px 5px; margin: 0 3px 3px 0; }
</style></head><body>
@php
  $inr = fn ($v) => 'INR ' . number_format((float) $v, 2);
  $unl = fn ($v) => $v === null ? 'Unlimited' : number_format((int) $v);
  $addr = fn ($p) => collect([$p['address'] ?? '', $p['state'] ?? ''])->filter()->implode(', ');
@endphp

<table class="box"><tr>
  <td><h1>{{ $gst > 0 ? 'TAX INVOICE' : 'INVOICE' }}</h1><div class="muted">Paid — thank you</div></td>
  <td class="r"><b>{{ $number }}</b><br><span class="muted">Date: {{ $date->format('d M Y') }}</span><br>
    <span class="muted">{{ ucfirst($order->gateway ?? 'online') }}{{ $order->method ? ' / ' . str_replace('_', ' ', $order->method) : '' }}{{ $order->razorpay_payment_id ? ' · ' . $order->razorpay_payment_id : '' }}</span></td>
</tr></table>

<table class="box" style="margin-top:14px"><tr>
  <td class="party"><div class="lbl">From</div><b>{{ $seller['name'] }}</b><br>
    @if($addr($seller)){{ $addr($seller) }}<br>@endif
    @if($seller['gstin'])GSTIN: {{ $seller['gstin'] }}<br>@endif @if($seller['pan'])PAN: {{ $seller['pan'] }}<br>@endif
    @if($seller['phone'])Phone: {{ $seller['phone'] }}<br>@endif
    <span class="muted">{{ collect([$seller['email'], $seller['website']])->filter()->implode(' · ') }}</span></td>
  <td class="party"><div class="lbl">Bill to</div><b>{{ $buyer['name'] }}</b><br>
    @if($addr($buyer)){{ $addr($buyer) }}<br>@endif
    @if($buyer['gstin'])GSTIN: {{ $buyer['gstin'] }}<br>@endif @if($buyer['pan'])PAN: {{ $buyer['pan'] }}<br>@endif
    @if($buyer['phone'])Phone: {{ $buyer['phone'] }}<br>@endif
    <span class="muted">{{ collect([$buyer['email'], $buyer['website']])->filter()->implode(' · ') }}</span></td>
</tr></table>

<h2>Items</h2>
<table>
  <tr><th style="width:5%">#</th><th>Description</th><th>Validity</th><th class="r">Amount</th></tr>
  @foreach($lines as $i => $l)
    <tr><td>{{ $i + 1 }}</td><td>{{ $l['desc'] }}</td><td>{{ $l['period'] }}</td><td class="r">{{ $inr($l['amount']) }}</td></tr>
  @endforeach
</table>
<table class="tot" style="width:55%;margin-left:45%;margin-top:6px">
  @if($discount > 0)
    <tr><td>Price (before coupon)</td><td class="r">{{ $inr($subtotal) }}</td></tr>
    <tr><td>Coupon applied{{ $order->coupon_code ? ': ' . $order->coupon_code : '' }}</td><td class="r">− {{ $inr($discount) }}</td></tr>
  @endif
  @if($gst > 0)
    <tr><td>Taxable value</td><td class="r">{{ $inr($taxable) }}</td></tr>
    <tr><td>CGST {{ rtrim(rtrim(number_format($gst / 2, 2), '0'), '.') }}% + SGST {{ rtrim(rtrim(number_format($gst / 2, 2), '0'), '.') }}% <span class="muted">(IGST {{ rtrim(rtrim(number_format($gst, 2), '0'), '.') }}% if outside state)</span></td><td class="r">{{ $inr($taxAmount) }}</td></tr>
  @endif
  <tr class="grand"><td>Total paid{{ $gst > 0 ? ' (incl. GST)' : '' }}</td><td class="r">{{ $inr($total) }}</td></tr>
</table>

@if($plan)
  <h2>Plan — {{ $plan['name'] }} <span class="muted">(valid {{ $plan['valid_to'] }})</span></h2>
  <div class="muted" style="margin-bottom:4px">Messages included: {{ $unl($plan['messages']) }}</div>

  <table class="two"><tr><td>
    <div class="lbl">Limits</div>
    <table>
      <tr><th>Resource</th><th class="r">Limit</th></tr>
      @foreach($plan['limits'] as $l)
        <tr><td>{{ $l['label'] }}{{ $l['monthly'] ? ' (per month)' : '' }}</td><td class="r">{{ $unl($l['value']) }}</td></tr>
      @endforeach
    </table>
  </td><td>
    <div class="lbl">Included features &amp; validity</div>
    <table>
      <tr><th>Feature</th><th>Valid</th></tr>
      @foreach($plan['features'] as $f)<tr><td>{{ $f['label'] }}</td><td>{{ $f['valid'] }}</td></tr>@endforeach
    </table>
    @if(count($plan['complimentary']))
      <div class="lbl" style="margin-top:10px">Complimentary features (free)</div>
      <table>
        <tr><th>Feature</th><th>Free period</th></tr>
        @foreach($plan['complimentary'] as $f)<tr><td>{{ $f['label'] }}</td><td>{{ $f['valid'] }}</td></tr>@endforeach
      </table>
    @endif
  </td></tr></table>
@endif

@if(count($addons))
  <h2>Add-ons</h2>
  <table><tr><th>Add-on</th><th>Type</th><th>Validity</th></tr>
    @foreach($addons as $a)<tr><td>{{ $a['name'] }}</td><td>{{ $a['type'] }}</td><td>{{ $a['period'] }}</td></tr>@endforeach
  </table>
@endif

<p class="muted" style="margin-top:22px">This is a computer-generated invoice and needs no signature. Amounts are in Indian rupees (INR).</p>
</body></html>
