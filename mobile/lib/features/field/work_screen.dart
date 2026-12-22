import 'dart:async';

import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../core/directions.dart';
import '../../core/outbox.dart';
import '../../l10n/strings.dart';
import '../market/market_format.dart';
import '../shell/status_chip.dart';
import 'qr_scan_screen.dart';
import 'sop_form.dart';

/// The day of the job: check in, fill the frozen SOP form, take photos, submit (Phase 3).
/// Every action goes through the [Outbox]: with no signal it is saved on the phone and sent later, in order.
class WorkScreen extends StatefulWidget {
  const WorkScreen({super.key, required this.assignmentId, this.scanQr});

  final String assignmentId;

  /// Opens the QR scanner; replaced in tests.
  final Future<String?> Function(BuildContext context)? scanQr;

  @override
  State<WorkScreen> createState() => _WorkScreenState();
}

class _WorkScreenState extends State<WorkScreen> {
  Map<String, dynamic>? work;
  Object? loadError;
  Map<String, dynamic> answers = {};
  Map<String, String> fieldErrors = {};
  final localPhotos = <String, int>{}; // photos taken but still queued, per field key
  String? message;
  bool messageIsError = false;
  bool busy = false;
  Timer? _autosave;
  late Outbox outbox;

  String get _base => '/me/assignments/${widget.assignmentId}';

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (work == null && loadError == null) {
      outbox = Outbox.of(SessionScope.of(context).api);
      outbox.addListener(_onOutbox);
      _load();
    }
  }

  @override
  void dispose() {
    _autosave?.cancel();
    outbox.removeListener(_onOutbox);
    super.dispose();
  }

  void _onOutbox() {
    if (mounted) setState(() {});
  }

  Future<void> _load() async {
    final api = SessionScope.of(context).api;
    await outbox.flush();
    try {
      final w = await api.get(_base);
      if (!mounted) return;
      setState(() {
        work = w;
        loadError = null;
        final a = w['answers'];
        if (answers.isEmpty && a is Map) answers = a.cast<String, dynamic>();
        if (outbox.pendingFor(widget.assignmentId) == 0) localPhotos.clear();
      });
    } catch (e) {
      if (mounted) setState(() => loadError = e);
    }
  }

  void _say(String text, {bool error = false}) => setState(() {
    message = text;
    messageIsError = error;
  });

  Future<SendResult> _queue(String kind, String method, String path, {Map<String, dynamic>? body, List<int>? bytes, Map<String, String> fields = const {}}) {
    final op = OutboxOp(id: newIdempotencyKey(), kind: kind, method: method, path: '$_base$path', body: body, fields: fields);
    return outbox.enqueue(op, bytes: bytes, fileName: bytes != null ? '${op.id}.jpg' : null);
  }

  Future<void> _report(SendResult r, String okKey) async {
    if (r == SendResult.sent) {
      _say(tr(context, okKey));
      await _load();
    } else if (r == SendResult.queued) {
      _say(tr(context, 'field.saved_offline'));
    } else {
      final e = outbox.lastRejection;
      setState(() => fieldErrors = ((e?.extra['fields'] as Map?) ?? const {}).map((k, v) => MapEntry('$k', '$v')));
      _say(e?.message ?? tr(context, 'field.failed'), error: true);
      await _load();
    }
  }

  Future<void> _checkIn({String? qr}) async {
    setState(() => busy = true);
    try {
      Fix? fix;
      try {
        fix = await FieldDevice.location.current();
      } catch (_) {
        if (qr == null) {
          if (mounted) _say(tr(context, 'field.location_unavailable'), error: true);
          return;
        }
      }
      final body = <String, dynamic>{
        'method': qr == null ? 'gps' : 'qr',
        'client_uuid': newIdempotencyKey(),
        'device_time': DateTime.now().toUtc().toIso8601String(),
        if (fix != null) ...{'lat': fix.lat, 'lng': fix.lng, 'accuracy_m': fix.accuracyM, 'mock_location': fix.mocked},
        'qr_token': ?qr,
      };
      await _report(await _queue('check_in', 'POST', '/check-in', body: body), 'field.checked_in');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _scan() async {
    final code = await (widget.scanQr ?? (ctx) => Navigator.of(ctx).push<String>(MaterialPageRoute(builder: (_) => const QrScanScreen())))(context);
    if (code != null && mounted) await _checkIn(qr: code);
  }

  Future<void> _addPhoto(Map<String, dynamic> field) async {
    final bytes = await FieldDevice.camera.take();
    if (bytes == null || !mounted) return;
    Fix? fix;
    try {
      fix = await FieldDevice.location.current();
    } catch (_) {}
    final key = field['key'] as String;
    final r = await _queue(
      'photo',
      'POST',
      '/photos',
      bytes: bytes,
      fields: {
        'category': (field['category'] ?? 'other') as String,
        'form_field_key': key,
        'client_uuid': newIdempotencyKey(),
        'captured_at': DateTime.now().toUtc().toIso8601String(),
        if (fix != null) ...{'lat': '${fix.lat}', 'lng': '${fix.lng}', 'accuracy_m': '${fix.accuracyM}'},
      },
    );
    if (r == SendResult.queued) setState(() => localPhotos[key] = (localPhotos[key] ?? 0) + 1);
    setState(() => fieldErrors.remove(key));
    await _report(r, 'field.photo_saved');
  }

  void _changed(String key, Object? value) {
    setState(() {
      answers[key] = value;
      fieldErrors.remove(key);
    });
    _autosave?.cancel();
    _autosave = Timer(const Duration(seconds: 2), () => _queue('draft', 'PUT', '/form', body: {'answers': answers}));
  }

  Future<void> _submit() async {
    _autosave?.cancel();
    setState(() => busy = true);
    try {
      await _report(await _queue('submit', 'POST', '/submit', body: {'answers': answers}), 'field.submitted');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _extension(String id, bool accept) async {
    try {
      await SessionScope.of(context).api.post('$_base/extensions/$id/decision', {'accept': accept});
      await _load();
    } on ApiException catch (e) {
      _say(e.message, error: true);
    }
  }

  Map<String, int> get _photoCounts {
    final counts = <String, int>{};
    for (final e in ((work?['evidence'] as List?) ?? const []).cast<Map<String, dynamic>>()) {
      final k = (e['form_field_key'] as String?) ?? '_${e['category']}';
      counts[k] = (counts[k] ?? 0) + 1;
    }
    localPhotos.forEach((k, n) => counts[k] = (counts[k] ?? 0) + n);
    return counts;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final w = work;
    final pending = outbox.pendingFor(widget.assignmentId);
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'field.title'))),
      body: w == null
          ? Center(
              child: loadError != null ? TextButton(onPressed: _load, child: Text(tr(context, 'common.retry'))) : Text(tr(context, 'common.loading')),
            )
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  Text((w['task'] as Map)['title'] as String, style: theme.textTheme.headlineSmall),
                  Text(when(context, w['starts_at'] as String, w['ends_at'] as String)),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: 8,
                    children: [
                      StatusChip(w['execution_status'] as String),
                      if (w['review_status'] != 'not_submitted') StatusChip(w['review_status'] as String),
                    ],
                  ),
                  if (pending > 0)
                    Card(
                      color: theme.colorScheme.secondaryContainer,
                      child: ListTile(
                        key: const Key('pending-banner'),
                        leading: const Icon(Icons.cloud_upload_outlined),
                        title: Text(tr(context, 'field.pending', {'n': '$pending'})),
                        subtitle: Text(tr(context, 'field.pending_hint')),
                        trailing: TextButton(onPressed: _load, child: Text(tr(context, 'common.retry'))),
                      ),
                    ),
                  if (message != null)
                    Padding(
                      padding: const EdgeInsets.only(top: 12),
                      child: Text(
                        message!,
                        key: const Key('field-message'),
                        style: TextStyle(color: messageIsError ? theme.colorScheme.error : theme.colorScheme.primary),
                      ),
                    ),
                  ..._body(context, w),
                ],
              ),
            ),
    );
  }

  /// "On my way" (ADR-070): offered from `on_the_way_from`; once sent it shows the time the company saw.
  List<Widget> _onTheWay(BuildContext context, Map<String, dynamic> w) {
    final sent = (w['timeline'] as Map?)?['on_the_way_at'] as String?;
    if (sent != null) {
      return [
        Card(
          child: ListTile(
            key: const Key('on-the-way-sent'),
            leading: const Icon(Icons.directions_walk),
            title: Text(tr(context, 'field.on_the_way_sent', {'t': baghdad(sent).toIso8601String().substring(11, 16)})),
          ),
        ),
        const SizedBox(height: 8),
      ];
    }
    final from = DateTime.tryParse('${w['on_the_way_from']}');
    if (from == null || DateTime.now().isBefore(from)) return const [];
    return [
      FilledButton.tonalIcon(
        key: const Key('on-the-way'),
        onPressed: busy || outbox.ops.any((o) => o.kind == 'on_the_way' && o.path == '$_base/on-the-way') ? null : _sendOnTheWay,
        icon: const Icon(Icons.directions_walk),
        label: Text(tr(context, 'field.on_the_way')),
      ),
      const SizedBox(height: 16),
    ];
  }

  Future<void> _sendOnTheWay() async {
    setState(() => busy = true);
    try {
      await _report(await _queue('on_the_way', 'POST', '/on-the-way'), 'field.on_the_way_done');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  List<Widget> _body(BuildContext context, Map<String, dynamic> w) {
    final theme = Theme.of(context);
    final exec = w['execution_status'] as String;
    final review = w['review_status'] as String;
    final correction = w['correction'] as Map<String, dynamic>?;
    final extension = ((w['extensions'] as List?) ?? const [])
        .cast<Map<String, dynamic>>()
        .where((e) => e['status'] == 'pending' && e['requested_by'] == 'requester')
        .firstOrNull;
    final rejection = outbox.lastRejection;
    final canFallback = rejection != null && (rejection.code == 'attendance.outside_geofence' || rejection.code == 'attendance.low_accuracy');
    return [
      const SizedBox(height: 16),
      if (exec == 'booked') ...[
        if (((w['task'] as Map)['address'] ?? '').toString().isNotEmpty) Text('${(w['task'] as Map)['address']}'),
        DirectionsButton(task: (w['task'] as Map).cast<String, dynamic>()),
        const SizedBox(height: 8),
        ..._onTheWay(context, w),
        Text(tr(context, 'field.checkin_hint')),
        const SizedBox(height: 12),
        FilledButton.icon(
          key: const Key('check-in'),
          onPressed: busy ? null : () => _checkIn(),
          icon: const Icon(Icons.my_location),
          label: Text(tr(context, 'field.check_in')),
        ),
        const SizedBox(height: 8),
        OutlinedButton.icon(
          key: const Key('scan-qr'),
          onPressed: busy ? null : _scan,
          icon: const Icon(Icons.qr_code_scanner),
          label: Text(tr(context, canFallback ? 'field.use_qr_now' : 'field.scan_qr')),
        ),
      ],
      if (exec == 'start_approval_pending')
        Card(
          child: ListTile(leading: const Icon(Icons.hourglass_top), title: Text(tr(context, 'field.waiting_site'))),
        ),
      if (exec == 'no_show')
        Card(
          child: ListTile(leading: const Icon(Icons.report_outlined), title: Text(tr(context, 'field.no_show'))),
        ),
      if (extension != null)
        Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(tr(context, 'field.extension_offer'), style: theme.textTheme.titleMedium),
                Text(
                  tr(context, 'field.extension_detail', {
                    'm': '${extension['additional_minutes']}',
                    'pay': iqd(context, extension['additional_pay_iqd'] as num),
                    'total': iqd(context, extension['new_total_iqd'] as num),
                  }),
                ),
                Row(
                  children: [
                    FilledButton(onPressed: () => _extension(extension['id'] as String, true), child: Text(tr(context, 'field.accept'))),
                    const SizedBox(width: 8),
                    TextButton(onPressed: () => _extension(extension['id'] as String, false), child: Text(tr(context, 'field.decline'))),
                  ],
                ),
              ],
            ),
          ),
        ),
      if (correction != null)
        Card(
          color: theme.colorScheme.errorContainer,
          child: ListTile(
            leading: const Icon(Icons.edit_note),
            title: Text(tr(context, 'field.correction_requested')),
            subtitle: Text('${correction['reason'] ?? ''}'),
          ),
        ),
      if (['in_progress', 'arrived', 'start_approval_pending'].contains(exec)) ...[
        if (w['sop'] != null)
          SopForm(
            schema: (w['sop'] as Map).cast<String, dynamic>(),
            answers: answers,
            photoCounts: _photoCounts,
            errors: fieldErrors,
            highlight: ((correction?['items'] as List?) ?? const []).cast<String>(),
            onChanged: _changed,
            onAddPhoto: _addPhoto,
          )
        else ...[
          SopForm(
            schema: {
              'sections': [
                {
                  'key': 'work',
                  'title': {'ar': tr(context, 'field.your_work'), 'en': tr(context, 'field.your_work')},
                  'fields': [
                    {
                      'key': 'after_photos',
                      'type': 'photo',
                      'category': 'after',
                      'label': {'ar': tr(context, 'field.after_photos'), 'en': tr(context, 'field.after_photos')},
                      'min_count': ((w['task'] as Map)['photo_requirements'] as List?)?.isNotEmpty == true ? 1 : 0,
                    },
                    {
                      'key': 'notes',
                      'type': 'text',
                      'label': {'ar': tr(context, 'field.notes'), 'en': tr(context, 'field.notes')},
                    },
                  ],
                },
              ],
            },
            answers: answers,
            photoCounts: {..._photoCounts, 'after_photos': (_photoCounts['after_photos'] ?? 0) + (_photoCounts['_after'] ?? 0)},
            errors: fieldErrors,
            onChanged: _changed,
            onAddPhoto: _addPhoto,
          ),
        ],
        const SizedBox(height: 16),
        if (exec == 'in_progress') FilledButton(key: const Key('submit-work'), onPressed: busy ? null : _submit, child: Text(tr(context, 'field.submit'))),
      ],
      if (exec == 'submitted' && review == 'under_review')
        Card(
          child: ListTile(
            leading: const Icon(Icons.task_alt),
            title: Text(tr(context, 'field.under_review')),
            subtitle: w['review_due_at'] != null
                ? Text(tr(context, 'field.auto_approve', {'at': when(context, w['review_due_at'] as String, w['review_due_at'] as String).split(' · ').first}))
                : null,
          ),
        ),
      if (review == 'approved')
        Card(
          child: ListTile(leading: const Icon(Icons.verified), title: Text(tr(context, 'field.approved')), subtitle: Text(tr(context, 'market.money_note'))),
        ),
      if (review == 'rejected' || review == 'rejected_pending_confirmation')
        Card(
          child: ListTile(leading: const Icon(Icons.cancel_outlined), title: Text(tr(context, 'field.rejected'))),
        ),
    ];
  }
}
