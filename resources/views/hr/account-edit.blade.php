@extends('layouts.app')

@section('title', 'Edit Worker Login')

@section('content')
<div class="page-head"><span class="finance-panel-kicker">Worker account</span><h2>Edit {{ $employee->fullName() }}'s login</h2><p>Change how this worker signs in and which work areas they can access.</p></div>
<form method="POST" action="{{ route('employees.account.update', $employee) }}">
    @csrf @method('PUT')
    <section class="form-card">
        <div class="form-grid">
            <div class="field"><label>Username</label><input value="{{ $account->username }}" readonly aria-readonly="true"><small>The login username is the staff number. It changes automatically if HR changes the staff number.</small></div>
            <div class="field"><label for="email">Email address</label><input type="email" id="email" name="email" value="{{ old('email', $account->email) }}"></div>
            <div class="field"><label for="role_id">Access role</label><select id="role_id" name="role_id" required>@foreach($roles as $role)<option value="{{ $role->id }}" @selected((int)old('role_id',$account->role_id)===$role->id)>{{ $role->name }}</option>@endforeach</select><small class="field-hint">Only roles below your own authority can be assigned.</small></div>
            <div class="field"><label for="department_id">Department</label><select id="department_id" name="department_id"><option value="">Use employment department</option>@foreach($departments as $department)<option value="{{ $department->id }}" @selected((int)old('department_id',$account->department_id)===$department->id)>{{ $department->name }}</option>@endforeach</select></div>
            @if($additional->isNotEmpty())<div class="field field--wide"><label class="check-label"><input type="checkbox" name="remove_additional" value="1" @checked(old('remove_additional'))> Remove additional access</label><small class="field-hint">This login also has access through: {{ $additional->join(', ') }}. It keeps this access unless you tick the box.</small></div>@endif
        </div>
    </section>
    <div class="form-actions"><button class="btn">Save login details</button><a class="btn btn--quiet" href="{{ route('employees.show',$employee) }}">Cancel</a></div>
</form>
@endsection
