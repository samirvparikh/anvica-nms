{{-- Shared period / customer filter for SLA pages. Expects $from, $to, $isAdmin, $customers, $customerId. --}}
<form method="GET" class="sla-filter-bar">
    @foreach(($keep ?? []) as $keepKey => $keepValue)
        <input type="hidden" name="{{ $keepKey }}" value="{{ $keepValue }}">
    @endforeach
    <div class="form-group">
        <label for="slaFrom">From</label>
        <input type="date" id="slaFrom" name="from" class="form-control" value="{{ $from->format('Y-m-d') }}">
    </div>
    <div class="form-group">
        <label for="slaTo">To</label>
        <input type="date" id="slaTo" name="to" class="form-control" value="{{ $to->format('Y-m-d') }}">
    </div>
    @if($isAdmin && $customers->isNotEmpty())
    <div class="form-group">
        <label for="slaCustomer">Customer</label>
        <select id="slaCustomer" name="user_id" class="form-control">
            <option value="">All customers</option>
            @foreach($customers as $customer)
                <option value="{{ $customer->id }}" {{ (int) $customerId === $customer->id ? 'selected' : '' }}>{{ $customer->name }}</option>
            @endforeach
        </select>
    </div>
    @endif
    <div class="sla-filter-quick">
        <a href="{{ request()->fullUrlWithQuery(['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()]) }}">This month</a>
        <a href="{{ request()->fullUrlWithQuery(['from' => now()->subMonthNoOverflow()->startOfMonth()->toDateString(), 'to' => now()->subMonthNoOverflow()->endOfMonth()->toDateString()]) }}">Last month</a>
        <a href="{{ request()->fullUrlWithQuery(['from' => now()->subDays(29)->toDateString(), 'to' => now()->toDateString()]) }}">Last 30 days</a>
    </div>
    <button type="submit" class="btn-add"><i class="fa-solid fa-filter"></i> Apply</button>
</form>
