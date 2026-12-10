import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../../l10n/strings.dart';

/// Scans the site's rotating check-in QR (REQ-ATT-004). A typed code is accepted too, for damaged cameras.
class QrScanScreen extends StatefulWidget {
  const QrScanScreen({super.key});

  @override
  State<QrScanScreen> createState() => _QrScanScreenState();
}

class _QrScanScreenState extends State<QrScanScreen> {
  bool done = false;
  final manual = TextEditingController();

  void _finish(String code) {
    if (done || code.isEmpty) return;
    done = true;
    Navigator.of(context).pop(code);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'field.scan_qr'))),
      body: Column(
        children: [
          Expanded(
            child: MobileScanner(
              onDetect: (capture) {
                final v = capture.barcodes.firstOrNull?.rawValue;
                if (v != null) _finish(v);
              },
              errorBuilder: (context, error) => Center(
                child: Padding(padding: const EdgeInsets.all(24), child: Text(tr(context, 'field.camera_unavailable'))),
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.all(16),
            child: Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: manual,
                    decoration: InputDecoration(labelText: tr(context, 'field.type_code')),
                  ),
                ),
                const SizedBox(width: 8),
                FilledButton(onPressed: () => _finish(manual.text.trim()), child: Text(tr(context, 'common.next'))),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
