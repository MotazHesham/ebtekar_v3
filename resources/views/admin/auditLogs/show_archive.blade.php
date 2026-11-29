@extends('layouts.admin')
@section('content')

<div class="card">
    <div class="card-header">
        {{ __('global.show') }} {{ __('cruds.auditLog.archive_history') }}
    </div>

    <div class="card-body">
        <div class="form-group">
            <div class="form-group">
                <a class="btn btn-default" href="{{ route('admin.audit-logs.archive') }}">
                    {{ __('global.back_to_list') }}
                </a>
            </div>
            <table class="table table-bordered table-striped">
                <tbody>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.id') }}</th>
                        <td>{{ $auditLogArchive->id }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.original_id') }}</th>
                        <td>{{ $auditLogArchive->original_id }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.description') }}</th>
                        <td>{{ $auditLogArchive->description }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.subject_id') }}</th>
                        <td>{{ $auditLogArchive->subject_id }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.subject_type') }}</th>
                        <td>{{ $auditLogArchive->subject_type }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.user_id') }}</th>
                        <td>{{ $auditLogArchive->user_id }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.properties') }}</th>
                        <td>{{ $auditLogArchive->properties }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.host') }}</th>
                        <td>{{ $auditLogArchive->host }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.created_at') }}</th>
                        <td>{{ $auditLogArchive->created_at }}</td>
                    </tr>
                    <tr>
                        <th>{{ __('cruds.auditLog.fields.archived_at') }}</th>
                        <td>{{ $auditLogArchive->archived_at }}</td>
                    </tr>
                </tbody>
            </table>
            <div class="form-group">
                <a class="btn btn-default" href="{{ route('admin.audit-logs.archive') }}">
                    {{ __('global.back_to_list') }}
                </a>
            </div>
        </div>
    </div>
</div>

@endsection
