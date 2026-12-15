@extends('adminlte::page')

@section('title', 'User Management')

@section('content_header')
    <div class="row align-items-center">
        <div class="col">
            <h1 class="m-0">User Management</h1>
        </div>
    </div>
@stop

@section('content')
    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title mb-0">Users List</h3>
                    <div class="card-tools">
                        <button type="button" id="bulkDeleteBtn" class="btn btn-danger btn-sm" style="display: none;">
                            <i class="fas fa-trash"></i> <span class="d-none d-lg-inline">Delete Selected</span><span class="d-lg-none">Delete</span>
                        </button>
                        <a href="{{ route('admin.users.create') }}" class="btn btn-primary btn-sm">
                            <i class="fas fa-plus"></i> <span class="d-none d-lg-inline">Add New User</span><span class="d-lg-none">Add</span>
                        </a>
                    </div>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table id="users-table" class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th style="width: 40px;">
                                    <input type="checkbox" id="selectAll" title="Select All">
                                </th>
                                <th>ID</th>
                                <th>Profile Picture</th>
                                <th>Username</th>
                                <th>Full Name</th>
                                <th>Email</th>
                                <th>Account Type</th>
                                <th>Role</th>
                                <th>Company</th>
                                <th>Email Status</th>
                                <th>Member Since</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($users as $user)
                                <tr>
                                    <td>
                                        <input type="checkbox" class="row-checkbox" name="user_ids[]" value="{{ $user->id }}"
                                               data-username="{{ $user->username }}">
                                    </td>
                                    <td>{{ $user->id }}</td>
                                    <td>
                                        <div class="profile-picture-container">
                                            @if($user->profile?->profile_picture && file_exists(public_path($user->profile->profile_picture)))
                                                <img src="{{ asset($user->profile->profile_picture) }}"
                                                     alt="{{ $user->username }}"
                                                     class="profile-picture"
                                                     style="width: 40px; height: 40px; object-fit: cover; border-radius: 50%; border: 2px solid #dee2e6;"
                                                     onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                            @endif
                                            <div class="profile-initial {{ $user->profile?->profile_picture && file_exists(public_path($user->profile->profile_picture)) ? 'd-none' : 'd-flex' }} align-items-center justify-content-center"
                                                 style="width: 40px; height: 40px; border-radius: 50%; background-color: #007bff; color: white; font-size: 16px; font-weight: bold; border: 2px solid #dee2e6;">
                                                {{ strtoupper(substr($user->username, 0, 1)) }}
                                            </div>
                                        </div>
                                    </td>
                                    <td>{{ $user->username }}</td>
                                    <td>
                                        @if($user->profile?->full_name)
                                            {{ $user->profile->full_name }}
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td>{{ $user->profile?->email ?? $user->email }}</td>
                                    <td>
                                        @if($user->account_type === 'company')
                                            <span class="badge badge-success">Company</span>
                                        @elseif($user->account_type === 'individual')
                                            <span class="badge badge-info">Individual</span>
                                        @elseif($user->account_type === 'provider')
                                            <span class="badge badge-primary">Provider</span>
                                        @else
                                            <span class="badge badge-secondary">{{ $user->account_type ? ucfirst($user->account_type) : 'Not Set' }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($user->role === 'admin')
                                            <span class="badge badge-success">Admin</span>
                                        @else
                                            <span class="badge badge-secondary">User</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($user->company?->name && $user->company?->id)
                                            <a href="{{ route('admin.companies.show', $user->company) }}?from=users"
                                               class="font-weight-bold js-users-company-link">{{ $user->company->name }}</a>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="badge badge-{{ $user->email_verified ? 'success' : 'warning' }}">
                                            <i class="fas fa-{{ $user->email_verified ? 'check' : 'times' }}"></i>
                                            {{ $user->email_verified ? 'Verified' : 'Unverified' }}
                                        </span>
                                    </td>
                                    <td>{{ $user->created_at?->format('M d, Y') ?? 'N/A' }}</td>
                                    <td>
                                        <div class="btn-group" role="group">
                                            <a href="{{ route('admin.users.show', $user) }}" class="btn btn-info btn-sm">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                            <a href="{{ route('admin.users.edit', $user) }}" class="btn btn-warning btn-sm">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                            @if(auth()->user()?->role === 'super_admin')
                                                <button type="button"
                                                        class="btn btn-secondary btn-sm js-assume-identity"
                                                        title="Assume Identity"
                                                        aria-label="Assume Identity"
                                                        data-user-name="{{ $user->profile?->full_name ?: $user->username }}"
                                                        data-company-name="{{ $user->company?->name ?: 'No company on file' }}"
                                                        data-url="{{ route('admin.users.assume-identity', $user) }}">
                                                    <i class="fas fa-user-shield"></i>
                                                </button>
                                            @endif
                                            <form method="POST" action="{{ route('admin.users.destroy', $user) }}"
                                                  style="display: inline;"
                                                  onsubmit="return confirm('Are you sure you want to delete this user?')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-danger btn-sm">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if(auth()->user()?->role === 'super_admin')
        <div class="modal fade" id="assumeIdentityModal" tabindex="-1" role="dialog" aria-labelledby="assumeIdentityTitle" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="assumeIdentityTitle">Assume Identity</h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <p id="assumeIdentityPrompt" class="mb-2"></p>
                        <p class="text-muted mb-0">This starts a read-only support session. It cannot change the user's data. The marketplace opens in a separate window, and the support credential is not put in the address.</p>
                        <div id="assumeIdentityAlert" class="alert mt-3 mb-0" style="display: none;" role="alert"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal" id="assumeIdentityClose">Close</button>
                        <button type="button" class="btn btn-primary" id="assumeIdentityConfirm">Start session</button>
                        <button type="button" class="btn btn-danger" id="assumeIdentityEnd" style="display: none;">End session</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@stop

@section('css')
    @include('partials.responsive-css')
    <style>
        #users-table a.js-users-company-link { color: var(--psm-primary); }
        #users-table a.js-users-company-link:hover { text-decoration: underline; }
    </style>
@stop

@section('js')
    @include('partials.admin-all-batches-js')
    <script>
        $(document).ready(function() {
            var table = $('#users-table').DataTable({
                "responsive": true,
                "lengthChange": true,
                "autoWidth": false,
                "scrollX": false,
                "pageLength": 25,
                "lengthMenu": [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                "order": [[ 1, "desc" ]],
                "language": {
                    "search": "Search:",
                    "lengthMenu": "Show _MENU_",
                    "info": "Showing _START_ to _END_ of _TOTAL_ users",
                    "infoEmpty": "No users available",
                    "infoFiltered": "(filtered from _MAX_ total)",
                    "zeroRecords": "No matching users found",
                    "paginate": {
                        "first": "First",
                        "last": "Last",
                        "next": "Next",
                        "previous": "Prev"
                    }
                },
                "columnDefs": [
                    {
                        "orderable": false,
                        "targets": [0, 1, 11] // Checkbox, ID, Actions
                    },
                    {
                        "searchable": false,
                        "targets": [0, 1, 2, 11] // Checkbox, ID, Profile Picture, Actions
                    },
                    {
                        "responsivePriority": 1,
                        "targets": 3 // Username - always visible
                    },
                    {
                        "responsivePriority": 2,
                        "targets": 11 // Actions - always visible
                    },
                    {
                        "responsivePriority": 3,
                        "targets": [6, 7] // Email and Account Type
                    }
                ],
                "dom": '<"row"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6"f>>' +
                       '<"row"<"col-sm-12"tr>>' +
                       '<"row"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>',
                "pagingType": "simple_numbers",
                "stateSave": true,
                "stateSaveCallback": function (settings, data) {
                    localStorage.setItem('DataTables_users-table', JSON.stringify(data));
                },
                "stateLoadCallback": function (settings) {
                    var raw = localStorage.getItem('DataTables_users-table');
                    if (!raw) {
                        return null;
                    }
                    var state = JSON.parse(raw);
                    if (state && Number(state.length) === -1) {
                        $(settings.nTable).data('adminRestoreAll', true);
                        state.length = 25;
                    }
                    return state;
                },
                "drawCallback": function() {
                    // Ensure buttons are properly aligned
                    $('.btn-group').each(function() {
                        $(this).css('display', 'flex');
                    });
                },
                "initComplete": function() {
                    var params = new URLSearchParams(window.location.search);
                    var pageParam = params.get('page');
                    var searchParam = params.get('search');
                    var changed = false;
                    if (searchParam !== null && searchParam !== '') {
                        table.search(searchParam);
                        changed = true;
                    }
                    if (pageParam !== null && pageParam !== '') {
                        var p = parseInt(pageParam, 10);
                        if (!isNaN(p) && p > 0) {
                            table.page(p - 1);
                            changed = true;
                        }
                    }
                    if (changed) {
                        table.draw(false);
                    }
                }
            });
            attachAdminAllBatches(table);

            // Company name → company detail with return context (page + global search)
            $('#users-table tbody').on('click', 'a.js-users-company-link', function(e) {
                e.preventDefault();
                var base = $(this).attr('href');
                var info = table.page.info();
                var u = new URL(base, window.location.origin);
                u.searchParams.set('from', 'users');
                var keyword = table.search();
                if (keyword) {
                    u.searchParams.set('search', keyword);
                } else {
                    u.searchParams.delete('search');
                }
                u.searchParams.set('page', (info.page + 1).toString());
                window.location.href = u.pathname + u.search;
            });
            $(window).on('resize', function() {
                table.columns.adjust().responsive.recalc();
            });

            // Add tooltip for truncated text
            $('#users-table tbody').on('mouseenter', 'td', function() {
                var $cell = $(this);
                if (this.offsetWidth < this.scrollWidth && !$cell.attr('title')) {
                    $cell.attr('title', $cell.text());
                }
            });

            // Bulk delete functionality
            var selectedUsers = [];

            // Select All checkbox
            $('#selectAll').on('change', function() {
                $('.row-checkbox').prop('checked', $(this).prop('checked'));
                updateBulkDeleteButton();
            });

            // Individual checkbox change
            $(document).on('change', '.row-checkbox', function() {
                updateBulkDeleteButton();
                // Update select all checkbox state
                var totalCheckboxes = $('.row-checkbox').length;
                var checkedCheckboxes = $('.row-checkbox:checked').length;
                $('#selectAll').prop('checked', totalCheckboxes === checkedCheckboxes);
            });

            function updateBulkDeleteButton() {
                var checked = $('.row-checkbox:checked');
                if (checked.length > 0) {
                    $('#bulkDeleteBtn').show().text('Delete Selected (' + checked.length + ')');
                } else {
                    $('#bulkDeleteBtn').hide();
                }
            }

            // Bulk delete button click
            $('#bulkDeleteBtn').on('click', function() {
                var selectedIds = [];
                var selectedNames = [];
                $('.row-checkbox:checked').each(function() {
                    selectedIds.push($(this).val());
                    selectedNames.push($(this).data('username'));
                });

                if (selectedIds.length === 0) {
                    alert('Please select at least one user to delete.');
                    return;
                }

                // Confirmation dialog
                var message = 'Are you sure you want to delete ' + selectedIds.length + ' user(s)?\n\n';
                message += 'Users to be deleted:\n';
                selectedNames.forEach(function(name, index) {
                    message += (index + 1) + '. ' + name + '\n';
                });
                message += '\nThis action cannot be undone!';

                if (confirm(message)) {
                    // Show loading state
                    $(this).prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Deleting...');

                    // Submit bulk delete
                    $.ajax({
                        url: '{{ route("admin.users.bulk-delete") }}',
                        method: 'POST',
                        data: {
                            _token: '{{ csrf_token() }}',
                            user_ids: selectedIds
                        },
                        success: function(response) {
                            if (response.success) {
                                // Show success message
                                alert('Successfully deleted ' + response.deleted_count + ' user(s).');
                                // Reload the page to refresh the table
                                location.reload();
                            } else {
                                alert('Error: ' + (response.message || 'Failed to delete users.'));
                            }
                        },
                        error: function(xhr) {
                            var message = 'An error occurred while deleting users.';
                            if (xhr.responseJSON && xhr.responseJSON.message) {
                                message = xhr.responseJSON.message;
                            }
                            alert(message);
                        },
                        complete: function() {
                            // Restore button state
                            $('#bulkDeleteBtn').prop('disabled', false).html('<i class="fas fa-trash"></i> <span class="d-none d-lg-inline">Delete Selected</span><span class="d-lg-none">Delete</span>');
                        }
                    });
                }
            });

            @if(auth()->user()?->role === 'super_admin')
            @php
                $frontendConfigured = (string) config('app.frontend_url');
                $frontendWithoutHash = preg_replace('/#.*$/', '', $frontendConfigured) ?? $frontendConfigured;
                $frontendWithoutHash = rtrim($frontendWithoutHash, '/');
                $assumeIdentityUrl = $frontendWithoutHash.'/#/assume-identity';
                $frontendParts = parse_url($assumeIdentityUrl);
                $frontendOrigin = '';
                if (is_array($frontendParts) && isset($frontendParts['scheme'], $frontendParts['host'])) {
                    $frontendOrigin = $frontendParts['scheme'].'://'.$frontendParts['host'];
                    if (! empty($frontendParts['port'])) {
                        $frontendOrigin .= ':'.$frontendParts['port'];
                    }
                }
            @endphp
            var assumeUrl = null;
            var assumeSessionId = null;
            var assumeEndTemplate = @json(route('admin.support-sessions.end', ['supportSession' => '__ID__']));
            var assumeCsrf = @json(csrf_token());
            var assumeFrontendOrigin = @json($frontendOrigin);
            var assumeIdentityUrl = @json($assumeIdentityUrl);
            var assumeWindow = null;
            var assumeReplyWindow = null;
            var assumeReplyOrigin = '';
            var assumeGrant = null;
            var assumeReadyNonce = null;
            var assumeHandoff = null;
            var assumeGrantPosts = 0;
            var assumeState = 'idle';
            var assumeTimeoutId = null;
            var ASSUME_OPEN_TIMEOUT_MS = 25000;

            function clearAssumeGrant() {
                assumeGrant = null;
            }

            function clearAssumeTimeout() {
                if (assumeTimeoutId !== null) {
                    window.clearTimeout(assumeTimeoutId);
                    assumeTimeoutId = null;
                }
            }

            function resetAssumeChannel() {
                clearAssumeGrant();
                clearAssumeTimeout();
                assumeReadyNonce = null;
                assumeReplyWindow = null;
                assumeReplyOrigin = '';
                assumeHandoff = null;
                assumeGrantPosts = 0;
            }

            function closeAssumeWindow() {
                if (!assumeWindow) {
                    return;
                }
                try {
                    if (assumeWindow.closed === false) {
                        assumeWindow.close();
                    }
                } catch (e) {}
                assumeWindow = null;
            }

            function freshAssumeIdentityUrl() {
                var stamp = Date.now().toString() + Math.random().toString(16).slice(2);
                var hashAt = assumeIdentityUrl.indexOf('#');
                var base = hashAt === -1 ? assumeIdentityUrl : assumeIdentityUrl.slice(0, hashAt);
                var hash = hashAt === -1 ? '' : assumeIdentityUrl.slice(hashAt);
                var joiner = base.indexOf('?') === -1 ? '?' : '&';
                return {
                    url: base + joiner + 'assume_handoff=' + encodeURIComponent(stamp) + hash,
                    name: 'psmAssumeIdentity' + stamp,
                    handoff: stamp
                };
            }

            function sameFrontendHost(origin) {
                if (!assumeFrontendOrigin || !origin || origin === '*') {
                    return false;
                }
                if (origin === assumeFrontendOrigin) {
                    return true;
                }
                try {
                    var actual = new URL(origin);
                    var expected = new URL(assumeFrontendOrigin);
                    if (actual.hostname !== expected.hostname || actual.port !== expected.port) {
                        return false;
                    }
                    return actual.protocol === 'https:' && expected.protocol === 'http:';
                } catch (e) {
                    return false;
                }
            }

            function assumeReturnUrl() {
                return window.location.origin + '/admin/users';
            }

            function logAssumeDebug(note, extra) {
                if (!window.console || typeof window.console.debug !== 'function') {
                    return;
                }
                var details = {
                    marketplace: assumeIdentityUrl,
                    expectedOrigin: assumeFrontendOrigin,
                    replyOrigin: assumeReplyOrigin || null,
                    handoff: assumeHandoff ? '[set]' : null,
                    ready: !!assumeReadyNonce,
                    grantPosts: assumeGrantPosts,
                    session: assumeSessionId || null,
                    state: assumeState
                };
                if (extra && typeof extra === 'object') {
                    Object.keys(extra).forEach(function (key) {
                        details[key] = extra[key];
                    });
                }
                window.console.debug('[Assume Identity]', note, details);
            }

            function showAssumeStatus(kind, text) {
                var alert = $('#assumeIdentityAlert');
                alert
                    .removeClass('alert-success alert-danger alert-info')
                    .addClass(kind === 'success' ? 'alert-success' : (kind === 'error' ? 'alert-danger' : 'alert-info'))
                    .text(text)
                    .show();
            }

            function markAssumeOpening() {
                assumeState = 'opening';
                showAssumeStatus('info', 'Opening the support session. Please wait...');
                $('#assumeIdentityConfirm').prop('disabled', true);
                clearAssumeTimeout();
                assumeTimeoutId = window.setTimeout(function () {
                    if (assumeState !== 'opening') {
                        return;
                    }
                    assumeState = 'failed';
                    logAssumeDebug('Timed out waiting for the marketplace handshake.');
                    showAssumeStatus('error', 'Unable to open the support session. Please try again.');
                    $('#assumeIdentityConfirm').show().prop('disabled', false);
                    if (assumeSessionId) {
                        $('#assumeIdentityEnd').show().prop('disabled', false);
                    }
                }, ASSUME_OPEN_TIMEOUT_MS);
            }

            function markAssumeSuccess() {
                if (assumeState === 'success') {
                    return;
                }
                assumeState = 'success';
                clearAssumeTimeout();
                showAssumeStatus('success', 'Support session opened successfully.');
                $('#assumeIdentityConfirm').hide().prop('disabled', false);
                if (assumeSessionId) {
                    $('#assumeIdentityEnd').show().prop('disabled', false);
                }
            }

            function markAssumeFailure(note, closePopup) {
                if (assumeState === 'success') {
                    logAssumeDebug('Ignored a late failure after success.', { note: note });
                    return;
                }
                assumeState = 'failed';
                clearAssumeTimeout();
                logAssumeDebug(note || 'Support session failed to open.');
                showAssumeStatus('error', 'Unable to open the support session. Please try again.');
                $('#assumeIdentityConfirm').show().prop('disabled', false);
                if (closePopup) {
                    closeAssumeWindow();
                }
                if (assumeSessionId) {
                    $('#assumeIdentityEnd').show().prop('disabled', false);
                }
            }

            function deliverGrant() {
                if (!assumeReplyWindow || !assumeReplyOrigin || assumeReplyOrigin === '*' || !assumeReadyNonce || !assumeGrant || typeof assumeGrant.token !== 'string') {
                    return false;
                }
                var sessionId = Number(assumeGrant.sessionId);
                if (!Number.isInteger(sessionId) || sessionId < 1) {
                    markAssumeFailure('Failure: invalid-grant. Session id from the server was not usable.', false);
                    return false;
                }
                try {
                    assumeReplyWindow.postMessage({
                        type: 'psm-support-grant',
                        nonce: assumeReadyNonce,
                        handoff: assumeHandoff,
                        access_token: assumeGrant.token,
                        session_id: sessionId,
                        return_url: assumeReturnUrl()
                    }, assumeReplyOrigin);
                } catch (e) {
                    markAssumeFailure('Failure: window-unreachable. The support credential could not be posted.', false);
                    return false;
                }
                assumeGrantPosts += 1;
                logAssumeDebug('Grant posted to the marketplace window.');
                markAssumeSuccess();
                return true;
            }

            window.addEventListener('message', function (event) {
                var data = event.data || {};
                if (data.type !== 'psm-support-ready' || typeof data.nonce !== 'string') return;
                if (!sameFrontendHost(event.origin)) {
                    logAssumeDebug('Failure: origin-mismatch.', { origin: event.origin });
                    return;
                }
                if (!event.source || !assumeHandoff) {
                    return;
                }
                var echoed = typeof data.handoff === 'string' ? data.handoff : '';
                var fromOpenedWindow = false;
                try {
                    fromOpenedWindow = !!assumeWindow && event.source === assumeWindow;
                } catch (e) {
                    fromOpenedWindow = false;
                }
                if (echoed) {
                    if (echoed !== assumeHandoff) {
                        logAssumeDebug('Ignored a ready message for a previous support window.');
                        return;
                    }
                } else if (!fromOpenedWindow) {
                    logAssumeDebug('Ignored a ready message that did not match this support window.');
                    return;
                }
                assumeReplyWindow = event.source;
                assumeReplyOrigin = event.origin;
                assumeReadyNonce = data.nonce;
                if (assumeGrant) {
                    deliverGrant();
                } else {
                    logAssumeDebug('Marketplace is ready. Waiting for the support session response.');
                }
            });

            $(document).on('click', '.js-assume-identity', function () {
                var button = $(this);
                assumeUrl = button.attr('data-url');
                assumeSessionId = null;
                assumeState = 'idle';
                clearAssumeTimeout();
                var name = button.attr('data-user-name') || 'this user';
                var company = button.attr('data-company-name') || 'No company on file';
                $('#assumeIdentityPrompt').text('Start a read-only support session as ' + name + ' (' + company + ')?');
                $('#assumeIdentityAlert').hide().removeClass('alert-success alert-danger alert-info').text('');
                $('#assumeIdentityConfirm').show().prop('disabled', false);
                $('#assumeIdentityEnd').hide().prop('disabled', false);
                $('#assumeIdentityModal').modal('show');
            });

            $('#assumeIdentityConfirm').on('click', function () {
                if (!assumeUrl) {
                    return;
                }
                if (!assumeFrontendOrigin) {
                    markAssumeFailure('The marketplace address is not configured.', false);
                    return;
                }
                var target = freshAssumeIdentityUrl();
                closeAssumeWindow();
                resetAssumeChannel();
                assumeHandoff = target.handoff;
                markAssumeOpening();
                var popup = window.open(target.url, target.name);
                if (!popup) {
                    assumeHandoff = null;
                    markAssumeFailure('Failure: window-creation. The browser blocked the marketplace window.', false);
                    return;
                }
                assumeWindow = popup;
                logAssumeDebug('Waiting for the marketplace page.');
                var button = $(this);
                $.ajax({
                    url: assumeUrl,
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': assumeCsrf
                    },
                    data: { _token: assumeCsrf },
                    success: function (response) {
                        var token = response.data ? response.data.access_token : null;
                        assumeSessionId = response.data ? response.data.session_id : null;
                        if (typeof token === 'string' && assumeSessionId) {
                            assumeGrant = { token: token, sessionId: assumeSessionId };
                            if (assumeReadyNonce) {
                                deliverGrant();
                            } else {
                                logAssumeDebug('Session created. Waiting for the marketplace ready message.');
                                showAssumeStatus('info', 'Opening the support session. Please wait...');
                            }
                            return;
                        }
                        markAssumeFailure('The server response did not include a session credential.', true);
                        button.prop('disabled', false);
                    },
                    error: function () {
                        resetAssumeChannel();
                        markAssumeFailure('Unable to start the support session.', true);
                        button.prop('disabled', false);
                    }
                });
            });

            $('#assumeIdentityEnd').on('click', function () {
                if (!assumeSessionId) {
                    return;
                }
                var button = $(this);
                button.prop('disabled', true);
                $.ajax({
                    url: assumeEndTemplate.replace('__ID__', assumeSessionId),
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': assumeCsrf
                    },
                    data: { _token: assumeCsrf },
                    success: function () {
                        clearAssumeGrant();
                        clearAssumeTimeout();
                        assumeSessionId = null;
                        assumeReadyNonce = null;
                        assumeReplyWindow = null;
                        assumeReplyOrigin = '';
                        assumeHandoff = null;
                        assumeState = 'idle';
                        closeAssumeWindow();
                        showAssumeStatus('success', 'Support session ended.');
                        button.hide();
                        $('#assumeIdentityConfirm').show().prop('disabled', false);
                    },
                    error: function () {
                        showAssumeStatus('error', 'Unable to end the support session. Please try again.');
                        button.prop('disabled', false);
                    }
                });
            });
            @endif
        });
    </script>
@stop
