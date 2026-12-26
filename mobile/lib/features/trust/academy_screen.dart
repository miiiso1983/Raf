import 'package:material_ui/material_ui.dart';

import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import 'common.dart';

/// RafGo Academy (REQ-ACA-001/002): orientation first, then professional and company courses.
class AcademyScreen extends StatelessWidget {
  const AcademyScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'aca.title'))),
      body: Loader(
        path: '/academy/courses',
        builder: (context, data, reload) {
          final items = ((data['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
          final passed = items.where((c) => c['certificate'] != null).length;
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
            children: [
              RgHeroCard(
                child: Row(children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(tr(context, 'aca.hero'), style: Theme.of(context).textTheme.titleLarge?.copyWith(color: Theme.of(context).colorScheme.onSurface)),
                      const SizedBox(height: 8),
                      Text(tr(context, 'aca.progress', {'p': '$passed', 'n': '${items.length}'}), style: TextStyle(color: rgAccentText(context), fontWeight: FontWeight.w800)),
                      const SizedBox(height: 10),
                      ClipRRect(
                        borderRadius: BorderRadius.circular(8),
                        child: LinearProgressIndicator(value: items.isEmpty ? 0 : passed / items.length, backgroundColor: Theme.of(context).colorScheme.surfaceContainerHigh, color: RafGoColors.brandTeal),
                      ),
                    ]),
                  ),
                  const SizedBox(width: 12),
                  Icon(Icons.school_rounded, size: 48, color: rgAccentText(context)),
                ]),
              ),
              const SizedBox(height: 12),
              if (items.isEmpty) EmptyNote(tr(context, 'aca.empty')),
              for (final c in items) _CourseCard(course: c, onChanged: reload),
            ],
          );
        },
      ),
    );
  }
}

class _CourseCard extends StatelessWidget {
  const _CourseCard({required this.course, required this.onChanged});
  final Map<String, dynamic> course;
  final VoidCallback onChanged;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final e = course['enrollment'] as Map?;
    final done = ((e?['completed_lessons'] as List?) ?? const []).length;
    final total = (course['lessons_count'] as num?)?.toInt() ?? 0;
    final cert = course['certificate'] != null;
    final kind = course['kind'] as String;
    return Card(
      child: InkWell(
        onTap: () async {
          await Navigator.of(context).push(MaterialPageRoute(builder: (_) => CourseScreen(courseId: course['id'] as String)));
          onChanged();
        },
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              RgIconTile(kind == 'orientation' ? Icons.flag_rounded : Icons.workspace_premium_rounded),
              const SizedBox(width: 12),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(pick(context, course['title']), style: theme.textTheme.titleMedium),
                  Text(course['organization'] as String? ?? tr(context, 'aca.kind.$kind'), style: theme.textTheme.bodySmall),
                ]),
              ),
              if (cert) RgMetaPill(Icons.verified_rounded, tr(context, 'aca.passed'), color: rgAccentText(context)),
            ]),
            const SizedBox(height: 12),
            Row(children: [
              Expanded(child: ClipRRect(borderRadius: BorderRadius.circular(8), child: LinearProgressIndicator(value: total == 0 ? 0 : done / total))),
              const SizedBox(width: 10),
              Text(tr(context, 'aca.lessons_done', {'d': '$done', 'n': '$total'}), style: theme.textTheme.labelMedium),
            ]),
            const SizedBox(height: 8),
            Wrap(spacing: 6, children: [
              RgMetaPill(Icons.schedule_rounded, tr(context, 'aca.minutes', {'n': '${course['estimated_minutes']}'})),
              RgMetaPill(Icons.quiz_outlined, tr(context, 'aca.questions', {'n': '${course['questions_count']}'})),
            ]),
          ]),
        ),
      ),
    );
  }
}

/// Lessons (mark each as done) and the quiz once every lesson is complete.
class CourseScreen extends StatelessWidget {
  const CourseScreen({super.key, required this.courseId});
  final String courseId;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'aca.course'))),
      body: Loader(
        path: '/academy/courses/$courseId',
        builder: (context, c, reload) {
          final theme = Theme.of(context);
          final lessons = ((c['lessons'] as List?) ?? const []).cast<Map<String, dynamic>>();
          final done = (((c['enrollment'] as Map?)?['completed_lessons'] as List?) ?? const []).cast<String>();
          final all = lessons.every((l) => done.contains(l['id']));
          final cert = c['certificate'] as Map?;
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
            children: [
              Text(pick(context, c['title']), style: theme.textTheme.headlineSmall),
              if (c['summary'] != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(pick(context, c['summary']), style: theme.textTheme.bodyMedium)),
              const SizedBox(height: 12),
              if (cert != null) _CertificateCard(cert: cert),
              RgSectionHeader(tr(context, 'aca.syllabus')),
              for (final (i, l) in lessons.indexed)
                Card(
                  child: ExpansionTile(
                    shape: const Border(),
                    leading: CircleAvatar(
                      radius: 16,
                      backgroundColor: done.contains(l['id']) ? rgAccentText(context) : theme.colorScheme.outline.withValues(alpha: .5),
                      child: done.contains(l['id']) ? const Icon(Icons.check_rounded, size: 18, color: Colors.white) : Text('${i + 1}', style: const TextStyle(fontWeight: FontWeight.w800)),
                    ),
                    title: Text(pick(context, l['title']), style: theme.textTheme.titleSmall),
                    subtitle: Text(tr(context, 'aca.lesson_kind.${l['kind']}'), style: theme.textTheme.bodySmall),
                    childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                    expandedCrossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      if (l['body'] != null) Text(pick(context, l['body'])),
                      if (l['video_url'] != null) Padding(padding: const EdgeInsets.only(top: 8), child: SelectableText(l['video_url'] as String, textDirection: TextDirection.ltr)),
                      if (!done.contains(l['id']))
                        Padding(
                          padding: const EdgeInsets.only(top: 12),
                          child: OutlinedButton(
                            key: Key('lesson-done-$i'),
                            onPressed: () async {
                              if (await runAction(context, (api) => api.post('/academy/courses/$courseId/lessons/${l['id']}/complete')) != null) reload();
                            },
                            child: Text(tr(context, 'aca.mark_done')),
                          ),
                        ),
                    ],
                  ),
                ),
              const SizedBox(height: 16),
              FilledButton.icon(
                key: const Key('start-quiz'),
                onPressed: all
                    ? () async {
                        await Navigator.of(context).push(MaterialPageRoute(builder: (_) => QuizScreen(course: c)));
                        reload();
                      }
                    : null,
                icon: const Icon(Icons.quiz_rounded),
                label: Text(tr(context, cert != null ? 'aca.retake' : 'aca.start_quiz')),
              ),
              if (!all) Padding(padding: const EdgeInsets.only(top: 8), child: Text(tr(context, 'aca.finish_lessons'), style: theme.textTheme.bodySmall, textAlign: TextAlign.center)),
            ],
          );
        },
      ),
    );
  }
}

class _CertificateCard extends StatelessWidget {
  const _CertificateCard({required this.cert});
  final Map cert;

  @override
  Widget build(BuildContext context) {
    return RgHeroCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Icon(Icons.workspace_premium_rounded, color: rgAccentText(context), size: 32),
          const SizedBox(width: 10),
          Expanded(child: Text(tr(context, 'aca.certificate'), style: Theme.of(context).textTheme.titleMedium?.copyWith(color: Theme.of(context).colorScheme.onSurface))),
          Text('${cert['score']}%', style: TextStyle(color: rgAccentText(context), fontWeight: FontWeight.w800, fontSize: 20)),
        ]),
        const SizedBox(height: 8),
        Text(pick(context, cert['course']), style: TextStyle(color: Theme.of(context).colorScheme.onSurface)),
        Text('${cert['issuer']}', style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 12)),
        const SizedBox(height: 8),
        SelectableText(cert['code'] as String, textDirection: TextDirection.ltr, style: TextStyle(color: Theme.of(context).colorScheme.onSurface, letterSpacing: 2, fontWeight: FontWeight.w700)),
        Text(tr(context, 'aca.verify_hint'), style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 12)),
      ]),
    );
  }
}

/// One question per page, then the score. The server never sends the right answers; it only says which were wrong.
class QuizScreen extends StatefulWidget {
  const QuizScreen({super.key, required this.course});
  final Map<String, dynamic> course;

  @override
  State<QuizScreen> createState() => _QuizScreenState();
}

class _QuizScreenState extends State<QuizScreen> {
  int index = 0;
  final answers = <String, List<int>>{};
  Map<String, dynamic>? result;
  bool busy = false;

  List<Map<String, dynamic>> get questions => ((widget.course['questions'] as List?) ?? const []).cast<Map<String, dynamic>>();

  Future<void> _submit() async {
    setState(() => busy = true);
    final r = await runAction(context, (api) => api.post('/academy/courses/${widget.course['id']}/attempts', {'answers': answers}));
    if (!mounted) return;
    setState(() {
      busy = false;
      result = r;
    });
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    if (result != null) return _result(context, result!);
    final q = questions[index];
    final multiple = q['multiple'] == true;
    final picked = answers[q['id']] ?? const [];
    final options = (q['options'] as List).cast<Object?>();
    final last = index == questions.length - 1;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'aca.quiz'))),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
        children: [
          Row(children: [
            Text(tr(context, 'aca.q_of', {'i': '${index + 1}', 'n': '${questions.length}'}), style: theme.textTheme.labelLarge?.copyWith(color: rgAccentText(context))),
            const SizedBox(width: 12),
            Expanded(child: ClipRRect(borderRadius: BorderRadius.circular(8), child: LinearProgressIndicator(value: (index + 1) / questions.length))),
          ]),
          const SizedBox(height: 20),
          Text(pick(context, q['prompt']), style: theme.textTheme.titleLarge),
          if (multiple) Padding(padding: const EdgeInsets.only(top: 4), child: Text(tr(context, 'aca.pick_all'), style: theme.textTheme.bodySmall)),
          const SizedBox(height: 16),
          for (final (i, o) in options.indexed)
            Padding(
              padding: const EdgeInsets.only(bottom: 10),
              child: _Option(
                key: Key('opt-$i'),
                label: pick(context, o),
                letter: Localizations.localeOf(context).languageCode == 'ar' ? 'أبجدهوزحطي'[i % 10] : String.fromCharCode(65 + i),
                selected: picked.contains(i),
                onTap: () => setState(() {
                  final cur = [...picked];
                  if (multiple) {
                    cur.contains(i) ? cur.remove(i) : cur.add(i);
                  } else {
                    cur
                      ..clear()
                      ..add(i);
                  }
                  answers[q['id'] as String] = cur;
                }),
              ),
            ),
          const SizedBox(height: 12),
          Row(children: [
            if (index > 0) Expanded(child: OutlinedButton(onPressed: () => setState(() => index--), child: Text(tr(context, 'common.back')))),
            if (index > 0) const SizedBox(width: 12),
            Expanded(
              child: FilledButton(
                key: const Key('quiz-next'),
                onPressed: picked.isEmpty || busy ? null : (last ? _submit : () => setState(() => index++)),
                child: Text(tr(context, last ? 'aca.submit' : 'common.next')),
              ),
            ),
          ]),
        ],
      ),
    );
  }

  Widget _result(BuildContext context, Map<String, dynamic> r) {
    final theme = Theme.of(context);
    final passed = r['passed'] == true;
    final wrong = ((r['review'] as List?) ?? const []).where((x) => (x as Map)['correct'] != true).length;
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'aca.quiz'))),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          const SizedBox(height: 24),
          Center(
            child: Container(
              width: 140,
              height: 140,
              alignment: Alignment.center,
              decoration: BoxDecoration(shape: BoxShape.circle, color: passed ? theme.colorScheme.primaryContainer : theme.colorScheme.errorContainer),
              child: Text('${r['score']}%', style: TextStyle(fontSize: 36, fontWeight: FontWeight.w800, color: passed ? rgAccentText(context) : theme.colorScheme.onErrorContainer)),
            ),
          ),
          const SizedBox(height: 20),
          Text(tr(context, passed ? 'aca.result_pass' : 'aca.result_fail', {'p': '${r['passing_score']}'}), style: theme.textTheme.titleLarge, textAlign: TextAlign.center),
          if (wrong > 0) Padding(padding: const EdgeInsets.only(top: 8), child: Text(tr(context, 'aca.wrong', {'n': '$wrong'}), textAlign: TextAlign.center, style: theme.textTheme.bodySmall)),
          const SizedBox(height: 20),
          if (r['certificate'] != null) _CertificateCard(cert: r['certificate'] as Map),
          const SizedBox(height: 20),
          FilledButton(onPressed: () => Navigator.of(context).pop(), child: Text(tr(context, 'aca.back_to_course'))),
        ],
      ),
    );
  }
}

class _Option extends StatelessWidget {
  const _Option({super.key, required this.label, required this.letter, required this.selected, required this.onTap});
  final String label;
  final String letter;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final accent = rgAccentText(context);
    return Semantics(
      selected: selected,
      button: true,
      child: Material(
        color: selected ? accent.withValues(alpha: .10) : theme.colorScheme.surface,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(RafGoRadius.lg), side: BorderSide(color: selected ? accent : theme.colorScheme.outline, width: selected ? 1.6 : 1)),
        child: InkWell(
          borderRadius: BorderRadius.circular(RafGoRadius.lg),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(14),
            child: Row(children: [
              CircleAvatar(radius: 16, backgroundColor: selected ? accent : theme.colorScheme.outline.withValues(alpha: .5), child: Text(letter, style: TextStyle(fontWeight: FontWeight.w800, color: selected ? Colors.white : theme.colorScheme.onSurface))),
              const SizedBox(width: 12),
              Expanded(child: Text(label, style: theme.textTheme.bodyLarge)),
              if (selected) Icon(Icons.check_circle_rounded, color: accent),
            ]),
          ),
        ),
      ),
    );
  }
}
