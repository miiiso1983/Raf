import 'package:material_ui/material_ui.dart';
import 'package:image_picker/image_picker.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';

/// Identity document capture and upload (REQ-VER-001). Files go to private storage; the app keeps no copy.
class DocumentsScreen extends StatefulWidget {
  const DocumentsScreen({super.key});

  @override
  State<DocumentsScreen> createState() => _DocumentsScreenState();
}

class _DocumentsScreenState extends State<DocumentsScreen> {
  static const types = ['national_id_front', 'national_id_back'];
  final uploaded = <String>{};
  String? busyType;
  String? error;

  Future<void> _pick(String type, ImageSource source) async {
    final api = SessionScope.of(context).api;
    final file = await ImagePicker().pickImage(source: source, maxWidth: 2400, imageQuality: 85);
    if (file == null) return;
    setState(() {
      busyType = type;
      error = null;
    });
    try {
      await api.upload('/me/verification/documents', field: 'file', bytes: await file.readAsBytes(), filename: 'doc.jpg', mime: 'image/jpeg', fields: {'doc_type': type});
      setState(() => uploaded.add(type));
    } on ApiException catch (e) {
      setState(() => error = e.field('file') ?? e.message);
    } finally {
      if (mounted) setState(() => busyType = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'worker.upload_docs'))),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Card(child: ListTile(leading: const Icon(Icons.lock_outline), title: Text(tr(context, 'docs.privacy')))),
          for (final t in types)
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Row(children: [
                    Expanded(child: Text(tr(context, 'docs.$t'), style: Theme.of(context).textTheme.titleMedium)),
                    if (uploaded.contains(t)) Chip(avatar: const Icon(Icons.check, size: 18), label: Text(tr(context, 'docs.uploaded'))),
                  ]),
                  if (busyType == t) const LinearProgressIndicator(),
                  Row(children: [
                    TextButton.icon(onPressed: busyType == null ? () => _pick(t, ImageSource.camera) : null, icon: const Icon(Icons.photo_camera), label: Text(tr(context, 'docs.camera'))),
                    TextButton.icon(onPressed: busyType == null ? () => _pick(t, ImageSource.gallery) : null, icon: const Icon(Icons.photo_library), label: Text(tr(context, 'docs.gallery'))),
                  ]),
                ]),
              ),
            ),
          if (error != null) Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
        ],
      ),
    );
  }
}
