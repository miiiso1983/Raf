import 'dart:typed_data';

import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';

/// Products of the booked task: photo, display instructions and the company's shelf plan (REQ-PRD-001).
class TaskProducts extends StatelessWidget {
  const TaskProducts({super.key, required this.assignmentId, required this.products, this.expanded = true});
  final String assignmentId;

  /// Open while the worker prepares; folded once the work form is what matters.
  final bool expanded;
  final List<Map<String, dynamic>> products;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      margin: const EdgeInsets.only(top: 16),
      clipBehavior: Clip.antiAlias,
      child: ExpansionTile(
          key: ValueKey('products-$expanded'),
          initiallyExpanded: expanded,
          shape: const Border(),
          leading: const Icon(Icons.inventory_2_outlined),
          title: Text('${tr(context, 'plan.products')} (${products.length})', style: theme.textTheme.titleMedium),
          childrenPadding: const EdgeInsetsDirectional.only(start: 12, end: 12, bottom: 12),
          expandedCrossAxisAlignment: CrossAxisAlignment.start,
          children: [
            for (final p in products)
              Padding(
                padding: const EdgeInsets.only(top: 10),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    ClipRRect(
                      borderRadius: BorderRadius.circular(10),
                      child: SizedBox(
                        width: 56,
                        height: 56,
                        child: p['image_url'] == null
                            ? _placeholder(theme)
                            : Image.network(
                                '${p['image_url']}',
                                headers: const {'User-Agent': ApiClient.userAgent},
                                fit: BoxFit.cover,
                                errorBuilder: (_, _, _) => _placeholder(theme),
                              ),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('${p['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                          Text(['${p['sku']}', if (p['packaging'] != null) '${p['packaging']}'].join(' · '), style: theme.textTheme.bodySmall),
                          if (p['display_instructions'] != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text('${p['display_instructions']}')),
                          if (p['has_planogram'] == true)
                            TextButton.icon(
                              key: Key('planogram-${p['id']}'),
                              icon: const Icon(Icons.grid_view_outlined, size: 18),
                              label: Text(tr(context, 'plan.open')),
                              onPressed: () => Navigator.of(context).push(
                                MaterialPageRoute(builder: (_) => PlanogramScreen(title: '${p['name']}', path: '/me/assignments/$assignmentId/products/${p['id']}/planogram')),
                              ),
                            ),
                        ],
                      ),
                    ),
                  ],
                ),
              ),
          ],
      ),
    );
  }

  Widget _placeholder(ThemeData theme) => ColoredBox(color: theme.colorScheme.surfaceContainerHighest, child: const Icon(Icons.inventory_2_outlined));
}

/// The shelf plan full screen, with pinch to zoom.
class PlanogramScreen extends StatefulWidget {
  const PlanogramScreen({super.key, required this.title, required this.path});
  final String title;
  final String path;

  @override
  State<PlanogramScreen> createState() => _PlanogramScreenState();
}

class _PlanogramScreenState extends State<PlanogramScreen> {
  Future<Uint8List>? data;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    data ??= SessionScope.of(context).api.bytes(widget.path);
  }

  void _retry() {
    final f = SessionScope.of(context).api.bytes(widget.path);
    setState(() {
      data = f;
    });
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('${tr(context, 'plan.title')}: ${widget.title}')),
      body: FutureBuilder<Uint8List>(
        future: data,
        builder: (context, snap) {
          if (snap.connectionState != ConnectionState.done) return const Center(child: CircularProgressIndicator());
          if (snap.hasError) {
            final e = snap.error;
            return Center(
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                Text(e is ApiException ? e.message : tr(context, 'plan.failed')),
                TextButton(onPressed: _retry, child: Text(tr(context, 'common.retry'))),
              ]),
            );
          }
          return InteractiveViewer(
            maxScale: 6,
            child: Center(child: Image.memory(snap.data!, key: const Key('planogram-image'), semanticLabel: tr(context, 'plan.title'), errorBuilder: (_, _, _) => Text(tr(context, 'plan.failed')))),
          );
        },
      ),
    );
  }
}
