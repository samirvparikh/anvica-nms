@extends('layouts.app')

@section('content')
<div class="page-header">
    <div class="page-title">
        <h1>SLA Business Hours</h1>
        <p>Outage time is counted against SLA only inside this window. Events outside it are queued for an admin decision.</p>
    </div>
    <div class="page-actions">
        <a href="{{ route('sla.outside-window') }}" class="btn-secondary sla-btn-outline"><i class="fa-solid fa-moon"></i> Outside-window queue</a>
    </div>
</div>

<div class="profile-card settings-card">
    <form method="POST" action="{{ route('sla.settings.update') }}">
        @csrf
        @method('PUT')

        <h3 class="settings-section-title">SLA Window</h3>
        <p class="settings-section-desc">Default is 10:00 – 19:00. An end time earlier than the start time means an overnight window.</p>

        <div class="settings-form-grid">
            <div class="form-group">
                <label for="business_start_time">Window starts</label>
                <input type="time" id="business_start_time" name="business_start_time" class="form-input" value="{{ old('business_start_time', $settings->business_start_time) }}" required>
                <x-field-error name="business_start_time" />
            </div>
            <div class="form-group">
                <label for="business_end_time">Window ends</label>
                <input type="time" id="business_end_time" name="business_end_time" class="form-input" value="{{ old('business_end_time', $settings->business_end_time) }}" required>
                <x-field-error name="business_end_time" />
            </div>
            <div class="form-group">
                <label for="timezone">Timezone</label>
                <input type="text" id="timezone" name="timezone" class="form-input" list="tzList" value="{{ old('timezone', $settings->tz()) }}" required>
                <datalist id="tzList">
                    @foreach(['Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Europe/London', 'UTC', 'America/New_York'] as $tz)
                        <option value="{{ $tz }}">
                    @endforeach
                </datalist>
                <x-field-error name="timezone" />
            </div>
            <div class="form-group">
                <label for="availability_target">Availability target (%)</label>
                <input type="number" step="0.001" min="0" max="100" id="availability_target" name="availability_target" class="form-input" value="{{ old('availability_target', $settings->availability_target) }}" required>
                <x-field-error name="availability_target" />
            </div>
        </div>

        <div class="form-group" style="margin-top: 1rem;">
            <label>Working days</label>
            @php $selectedDays = array_map('intval', old('working_days', $settings->workingDays())); @endphp
            <div class="sla-day-picker">
                @foreach($days as $num => $label)
                    <label class="sla-day {{ in_array($num, $selectedDays, true) ? 'on' : '' }}">
                        <input type="checkbox" name="working_days[]" value="{{ $num }}" {{ in_array($num, $selectedDays, true) ? 'checked' : '' }} onchange="this.parentElement.classList.toggle('on', this.checked)">
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            <x-field-error name="working_days" />
        </div>

        <div class="form-group" style="margin-top: 1rem;">
            <label for="holidays">Holidays (not counted)</label>
            <textarea id="holidays" name="holidays" class="form-input" rows="3" placeholder="2026-01-26, 2026-08-15, 2026-10-02">{{ old('holidays', implode(', ', $settings->holidayDates())) }}</textarea>
            <span class="form-hint">Dates as YYYY-MM-DD, separated by commas or new lines.</span>
        </div>

        <h3 class="settings-section-title" style="margin-top: 2rem;">Outside-window outages</h3>
        <p class="settings-section-desc">How an outage that touches time outside the window counts <strong>until an admin decides</strong> on the Outside-Window queue.</p>

        <div class="sla-radio-list">
            @foreach($treatments as $value => $label)
                <label class="sla-radio">
                    <input type="radio" name="pending_treatment" value="{{ $value }}" {{ old('pending_treatment', $settings->pending_treatment) === $value ? 'checked' : '' }}>
                    <span>
                        <strong>{{ $label }}</strong>
                        <small>
                            @switch($value)
                                @case('in_window_only') Only the minutes that fall inside {{ $settings->windowLabel() }} reduce availability. @break
                                @case('count') The whole outage, including night / weekend time, reduces availability. @break
                                @case('exclude') The outage is ignored for SLA. @break
                            @endswitch
                        </small>
                    </span>
                </label>
            @endforeach
        </div>

        <label class="sla-radio" style="margin-top: 1rem;">
            <input type="checkbox" name="reclassify" value="1">
            <span><strong>Re-classify existing outages</strong>
                <small>Re-check past outages against the new window. Decisions already made by an admin are kept.</small></span>
        </label>

        <div class="profile-form-actions">
            <button type="submit" class="btn-save">Save SLA Settings</button>
        </div>
    </form>
</div>
@endsection
