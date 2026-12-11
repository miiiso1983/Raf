import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../l10n/strings.dart';
import 'work_review_screen.dart';

/// Submitted work waiting for the company's review, oldest first.
class ReviewQueueScreen extends StatefulWidget {
  const ReviewQueueScreen({super.key, required this.orgId});
  final String orgId;

  @override
  State<ReviewQueueScreen> createState() => _ReviewQueueScreenState();
}

class _ReviewQueueScreenState extends State<ReviewQueueScreen> {
  List<Map<String, dynamic>>? rows;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (rows == null && error == null) _load();
  }

  Future<void> _load() async {
    try {
      final r = await SessionScope.of(context).api.get('/organizations/${widget.orgId}/work/review-queue');
      if (mounted) setState(() => rows = (r['data'] as List).cast<Map<String, dynamic>>());
    } on Exception catch (e) {
      if (mounted) setState(() => error = '$e');
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'co.to_review'))),
      body: rows == null
          ? Center(child: error == null ? const CircularProgressIndicator() : Text(error!))
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.all(12),
                children: [
                  if (rows!.isEmpty)
                    Padding(
                      padding: const EdgeInsets.all(32),
                      child: Center(child: Text(tr(context, 'co.queue_empty'))),
                    ),
                  for (final r in rows!)
                    Card(
                      child: ListTile(
                        key: Key('queue-${r['assignment_id']}'),
                        leading: const Icon(Icons.photo_library_outlined),
                        title: Text('${r['title']}'),
                        subtitle: Text('${r['worker']} · ${tr(context, 'co.photos_n', {'n': '${r['photos']}'})}'),
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () => Navigator.of(context)
                            .push(
                              MaterialPageRoute(
                                builder: (_) => WorkReviewScreen(orgId: widget.orgId, taskId: r['task_id'] as String, assignmentId: r['assignment_id'] as String),
                              ),
                            )
                            .then((_) => _load()),
                      ),
                    ),
                ],
              ),
            ),
    );
  }
}
