<div class="field"><label for="reason">Reason for the change <span class="req">required</span></label>
    <input id="reason" name="reason" value="{{ old('reason') }}" maxlength="255" required>
    @error('reason')<p class="field-error">{{ $message }}</p>@enderror</div>
<div><button type="submit" class="btn btn--inline">Save</button></div>
