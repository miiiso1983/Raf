import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

import 'api_client.dart';

/// One queued field action. Check-ins and photos carry a client UUID, so replaying them after a lost response is safe
/// (the server answers with the original record — REQ-EVD-007, REQ-OFF-003).
class OutboxOp {
  OutboxOp({
    required this.id,
    required this.kind,
    required this.method,
    required this.path,
    this.body,
    this.filePath,
    this.fields = const {},
    this.attempts = 0,
    this.label = '',
  });

  factory OutboxOp.fromJson(Map<String, dynamic> j) => OutboxOp(
    id: j['id'] as String,
    kind: j['kind'] as String,
    method: j['method'] as String,
    path: j['path'] as String,
    body: (j['body'] as Map?)?.cast<String, dynamic>(),
    filePath: j['file'] as String?,
    fields: ((j['fields'] as Map?) ?? const {}).cast<String, String>(),
    attempts: (j['attempts'] as int?) ?? 0,
    label: (j['label'] as String?) ?? '',
  );

  final String id;
  final String kind; // check_in, photo, draft, submit
  final String method;
  final String path;
  final Map<String, dynamic>? body;
  final String? filePath;
  final Map<String, String> fields;
  int attempts;
  final String label;

  Map<String, dynamic> toJson() => {
    'id': id,
    'kind': kind,
    'method': method,
    'path': path,
    'body': body,
    'file': filePath,
    'fields': fields,
    'attempts': attempts,
    'label': label,
  };
}

/// Where queued actions and photo bytes wait while offline. The app keeps them in its private documents folder.
abstract class OutboxStore {
  Future<List<OutboxOp>> load();
  Future<void> save(List<OutboxOp> ops);
  Future<String> keepFile(String name, List<int> bytes);
  Future<List<int>> readFile(String path);
  Future<void> deleteFile(String path);
}

class FileOutboxStore implements OutboxStore {
  Future<Directory> _dir() async {
    final d = Directory('${(await getApplicationDocumentsDirectory()).path}/rafgo_outbox');
    if (!d.existsSync()) d.createSync(recursive: true);
    return d;
  }

  @override
  Future<List<OutboxOp>> load() async {
    final f = File('${(await _dir()).path}/queue.json');
    if (!f.existsSync()) return [];
    return (jsonDecode(await f.readAsString()) as List).map((e) => OutboxOp.fromJson((e as Map).cast<String, dynamic>())).toList();
  }

  @override
  Future<void> save(List<OutboxOp> ops) async => File('${(await _dir()).path}/queue.json').writeAsString(jsonEncode(ops.map((o) => o.toJson()).toList()));

  @override
  Future<String> keepFile(String name, List<int> bytes) async {
    final f = File('${(await _dir()).path}/$name');
    await f.writeAsBytes(bytes, flush: true);
    return f.path;
  }

  @override
  Future<List<int>> readFile(String path) => File(path).readAsBytes();

  @override
  Future<void> deleteFile(String path) async {
    final f = File(path);
    if (f.existsSync()) await f.delete();
  }
}

class MemoryOutboxStore implements OutboxStore {
  List<OutboxOp> saved = [];
  final files = <String, List<int>>{};

  @override
  Future<List<OutboxOp>> load() async => [...saved];
  @override
  Future<void> save(List<OutboxOp> ops) async => saved = [...ops];
  @override
  Future<String> keepFile(String name, List<int> bytes) async {
    files['mem://$name'] = bytes;
    return 'mem://$name';
  }

  @override
  Future<List<int>> readFile(String path) async => files[path]!;
  @override
  Future<void> deleteFile(String path) async => files.remove(path);
}

/// The result of trying to send an action now.
enum SendResult { sent, queued, rejected }

/// Offline queue for field work (REQ-OFF-001, REQ-OFF-003): actions are stored first, then sent in order.
/// Network failures keep them queued; a server refusal (4xx) removes the action and reports the reason.
class Outbox extends ChangeNotifier {
  Outbox(this.api, this.store);

  final ApiClient api;
  final OutboxStore store;
  List<OutboxOp> ops = [];
  bool _loaded = false;
  bool _flushing = false;

  /// Last server refusal, shown to the worker (e.g. outside the geofence).
  ApiException? lastRejection;

  /// Last server answer per op id (so the screen can read e.g. the new execution status).
  final results = <String, Map<String, dynamic>>{};

  Future<void> ensureLoaded() async {
    if (_loaded) return;
    ops = await store.load();
    _loaded = true;
  }

  int pendingFor(String assignmentId) => ops.where((o) => o.path.contains('/me/assignments/$assignmentId/')).length;

  Future<SendResult> enqueue(OutboxOp op, {List<int>? bytes, String? fileName}) async {
    await ensureLoaded();
    final stored = bytes != null
        ? OutboxOp(
            id: op.id,
            kind: op.kind,
            method: op.method,
            path: op.path,
            fields: op.fields,
            label: op.label,
            filePath: await store.keepFile(fileName ?? op.id, bytes),
          )
        : op;
    if (op.kind == 'draft') ops.removeWhere((o) => o.kind == 'draft' && o.path == op.path); // only the latest autosave matters
    ops.add(stored);
    await store.save(ops);
    notifyListeners();
    await flush();
    if (ops.any((o) => o.id == op.id)) return SendResult.queued;
    return results.containsKey(op.id) ? SendResult.sent : SendResult.rejected;
  }

  /// Sends queued actions in order; stops at the first network failure so order is preserved.
  Future<void> flush() async {
    await ensureLoaded();
    if (_flushing) return;
    _flushing = true;
    try {
      while (ops.isNotEmpty) {
        final op = ops.first;
        try {
          results[op.id] = await _send(op);
          lastRejection = null;
        } on ApiException catch (e) {
          if (e.status >= 500) break; // server trouble: keep and retry later
          lastRejection = e;
        } on http.ClientException {
          op.attempts++;
          break;
        } on SocketException {
          op.attempts++;
          break;
        }
        ops.removeAt(0);
        if (op.filePath != null) await store.deleteFile(op.filePath!);
        await store.save(ops);
      }
    } finally {
      _flushing = false;
      await store.save(ops);
      notifyListeners();
    }
  }

  Future<Map<String, dynamic>> _send(OutboxOp op) async {
    if (op.kind == 'photo') {
      return api.upload(op.path, field: 'file', bytes: await store.readFile(op.filePath!), filename: '${op.id}.jpg', mime: 'image/jpeg', fields: op.fields);
    }
    return switch (op.method) {
      'PUT' => api.put(op.path, op.body ?? const {}),
      _ => api.post(op.path, op.body),
    };
  }

  static final _byApi = Expando<Outbox>();

  /// One outbox per API client.
  static Outbox of(ApiClient api, {OutboxStore? store}) => _byApi[api] ??= Outbox(api, store ?? FieldDevice.store);
}

/// Device capabilities used by field screens; replaced with fakes in tests.
class FieldDevice {
  static LocationSource location = GeolocatorLocation();
  static CameraSource camera = PickerCamera();
  static OutboxStore store = FileOutboxStore();
}

class Fix {
  const Fix(this.lat, this.lng, this.accuracyM, {this.mocked = false});
  final double lat;
  final double lng;
  final int accuracyM;
  final bool mocked;
}

abstract class LocationSource {
  Future<Fix> current();
}

abstract class CameraSource {
  /// Takes a photo with the in-app camera (gallery is off by default, REQ-EVD-001); null when cancelled.
  Future<List<int>?> take();
}

/// Platform implementations live in field_device_io.dart to keep this file free of plugin imports in tests.
class GeolocatorLocation implements LocationSource {
  static Future<Fix> Function()? impl;
  @override
  Future<Fix> current() => (impl ?? (() async => throw UnsupportedError('location')))();
}

class PickerCamera implements CameraSource {
  static Future<List<int>?> Function()? impl;
  @override
  Future<List<int>?> take() => (impl ?? (() async => null))();
}
