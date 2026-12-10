import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../shell/status_chip.dart';
import 'documents_screen.dart';
import 'worker_profile_wizard.dart';

class WorkerHomeScreen extends StatefulWidget {
  const WorkerHomeScreen({super.key});

  @override
  State<WorkerHomeScreen> createState() => _WorkerHomeScreenState();
}

class _WorkerHomeScreenState extends State<WorkerHomeScreen> {
  Future<Map<String, dynamic>>? status;
  String? notice;
  String? error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    status ??= SessionScope.of(context).api.get('/me/verification');
  }

  void _reload() {
    final f = SessionScope.of(context).api.get('/me/verification');
    setState(() {
      status = f;
    });
  }

  Future<void> _submit() async {
    final s = SessionScope.of(context);
    final msg = tr(context, 'worker.submitted');
    try {
      await s.api.post('/me/verification/submit');
      setState(() {
        notice = msg;
        error = null;
      });
      await s.loadMe();
    } on ApiException catch (e) {
      setState(() => error = e.message);
    }
    _reload();
  }

  Future<void> _open(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));
    _reload();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'worker.home')), actions: commonActions(context)),
      body: RefreshIndicator(
        onRefresh: () async => _reload(),
        child: FutureBuilder<Map<String, dynamic>>(
          future: status,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return Center(child: Text(tr(context, 'common.loading')));
            if (snap.hasError) {
              return Center(child: TextButton(onPressed: _reload, child: Text(tr(context, 'common.retry'))));
            }
            final v = snap.data!;
            final st = v['status'] as String;
            final canBook = v['can_book'] == true;
            final editable = !['verification_pending', 'under_review', 'verified', 'suspended'].contains(st);
            return ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(tr(context, 'worker.status'), style: Theme.of(context).textTheme.titleMedium),
                Align(alignment: AlignmentDirectional.centerStart, child: StatusChip(st)),
                const SizedBox(height: 8),
                Text(tr(context, canBook ? 'worker.can_book_yes' : 'worker.can_book_no')),
                if (notice != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(notice!)),
                if (error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(error!, style: TextStyle(color: Theme.of(context).colorScheme.error))),
                const SizedBox(height: 16),
                ListTile(leading: const Icon(Icons.person_outline), title: Text(tr(context, 'worker.edit_profile')), onTap: () => _open(const WorkerProfileWizard())),
                if (editable) ...[
                  ListTile(
                    leading: const Icon(Icons.badge_outlined),
                    title: Text(tr(context, 'worker.upload_docs')),
                    subtitle: Text(((v['documents'] as List?) ?? const []).map((d) => tr(context, 'docs.$d')).join('، ')),
                    onTap: () => _open(const DocumentsScreen()),
                  ),
                  const SizedBox(height: 8),
                  FilledButton(key: const Key('submit-verification'), onPressed: _submit, child: Text(tr(context, 'worker.submit'))),
                ],
              ],
            );
          },
        ),
      ),
    );
  }
}
