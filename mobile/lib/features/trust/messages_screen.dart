import 'package:material_ui/material_ui.dart';

import '../../app.dart';
import '../../core/api_client.dart';
import '../../l10n/strings.dart';
import '../../theme/rafgo_tokens.dart';
import '../../theme/rg_widgets.dart';
import '../market/market_format.dart';
import 'common.dart';

/// Conversations with companies about bookings, campaign channels and support (REQ-MSG-001).
class ConversationsScreen extends StatelessWidget {
  const ConversationsScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'msg.title'))),
      floatingActionButton: FloatingActionButton.extended(
        key: const Key('new-support'),
        onPressed: () => _support(context),
        icon: const Icon(Icons.support_agent_rounded),
        label: Text(tr(context, 'msg.support')),
      ),
      body: Loader(
        path: '/conversations',
        builder: (context, data, reload) {
          final items = ((data['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
          if (items.isEmpty) return ListView(children: [EmptyNote(tr(context, 'msg.none'))]);
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 96),
            children: [
              for (final c in items)
                Card(
                  child: ListTile(
                    contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                    leading: RgIconTile(switch (c['type']) { 'support' => Icons.support_agent_rounded, 'campaign' => Icons.campaign_rounded, _ => Icons.storefront_rounded }),
                    title: Text(c['title'] as String? ?? '', maxLines: 1, overflow: TextOverflow.ellipsis),
                    subtitle: Text(((c['last_message'] as Map?)?['preview'] as String?) ?? tr(context, 'msg.type.${c['type']}'), maxLines: 1, overflow: TextOverflow.ellipsis),
                    trailing: (c['unread'] as num? ?? 0) > 0
                        ? CircleAvatar(radius: 12, backgroundColor: RafGoColors.brandTurquoise, child: Text('${c['unread']}', style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w800, color: RafGoColors.brandNavy)))
                        : null,
                    onTap: () async {
                      await Navigator.of(context).push(MaterialPageRoute(builder: (_) => ChatScreen(conversationId: c['id'] as String, title: c['title'] as String? ?? '')));
                      reload();
                    },
                  ),
                ),
            ],
          );
        },
      ),
    );
  }

  Future<void> _support(BuildContext context) async {
    final subject = TextEditingController();
    final body = TextEditingController();
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (ctx) => Padding(
        padding: EdgeInsets.fromLTRB(20, 20, 20, 20 + MediaQuery.of(ctx).viewInsets.bottom),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(tr(ctx, 'msg.support'), style: Theme.of(ctx).textTheme.titleLarge),
          const SizedBox(height: 12),
          TextField(controller: subject, decoration: InputDecoration(labelText: tr(ctx, 'msg.subject'))),
          const SizedBox(height: 12),
          TextField(controller: body, maxLines: 4, decoration: InputDecoration(labelText: tr(ctx, 'msg.first_message'))),
          const SizedBox(height: 16),
          FilledButton(onPressed: () => Navigator.of(ctx).pop(true), child: Text(tr(ctx, 'msg.start'))),
        ]),
      ),
    );
    if (ok != true || !context.mounted) return;
    final c = await runAction(context, (api) => api.post('/conversations', {'type': 'support', 'subject': subject.text, 'body': body.text}));
    if (c != null && context.mounted) {
      await Navigator.of(context).push(MaterialPageRoute(builder: (_) => ChatScreen(conversationId: c['id'] as String, title: c['title'] as String? ?? '')));
    }
  }
}

/// One conversation. Phone numbers typed before work starts are masked by the server; the app says so.
class ChatScreen extends StatefulWidget {
  const ChatScreen({super.key, required this.conversationId, required this.title});
  final String conversationId;
  final String title;

  @override
  State<ChatScreen> createState() => _ChatScreenState();
}

class _ChatScreenState extends State<ChatScreen> {
  final input = TextEditingController();
  List<Map<String, dynamic>> items = const [];
  Map<String, dynamic>? conv;
  bool busy = false;
  String? error;

  String get base => '/conversations/${widget.conversationId}';

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (conv == null) _load();
  }

  Future<void> _load() async {
    final api = SessionScope.of(context).api;
    try {
      final r = await api.get('$base/messages');
      final list = ((r['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
      setState(() {
        conv = r['conversation'] as Map<String, dynamic>?;
        items = list;
      });
      final last = list.where((m) => m['mine'] != true).lastOrNull;
      if (last != null) await api.post('$base/read', {'message_id': last['id']});
    } on ApiException catch (e) {
      setState(() => error = e.message);
    }
  }

  Future<void> _send() async {
    final text = input.text.trim();
    if (text.isEmpty) return;
    setState(() => busy = true);
    try {
      await SessionScope.of(context).api.post('$base/messages', {'body': text, 'client_uuid': newIdempotencyKey()});
      input.clear();
      await _load();
    } on ApiException catch (e) {
      setState(() => error = e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _report() async {
    var reason = 'abuse';
    final details = TextEditingController();
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setSheet) => SingleChildScrollView(
          padding: EdgeInsets.fromLTRB(20, 20, 20, 20 + MediaQuery.of(ctx).viewInsets.bottom),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text(tr(ctx, 'msg.report_reason'), style: Theme.of(ctx).textTheme.titleLarge),
            const SizedBox(height: 12),
            Wrap(spacing: 8, runSpacing: 8, children: [
              for (final r in const ['abuse', 'spam', 'fraud', 'inappropriate', 'other'])
                ChoiceChip(key: Key('report-$r'), label: Text(tr(ctx, 'msg.reason.$r')), selected: reason == r, onSelected: (_) => setSheet(() => reason = r)),
            ]),
            const SizedBox(height: 12),
            TextField(controller: details, maxLines: 3, decoration: InputDecoration(labelText: tr(ctx, 'msg.report_details'))),
            const SizedBox(height: 16),
            FilledButton(key: const Key('report-send'), onPressed: () => Navigator.of(ctx).pop(true), child: Text(tr(ctx, 'msg.report_send'))),
          ]),
        ),
      ),
    );
    if (ok != true || !mounted) return;
    final r = await runAction(context, (api) => api.post('$base/report', {'reason': reason, if (details.text.trim().isNotEmpty) 'details': details.text.trim()}));
    if (r != null && mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(tr(context, 'msg.report_done'))));
  }

  Future<void> _toggleBlock() async {
    final unblock = conv?['blocked_by_me'] == true;
    if (!unblock) {
      final ok = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text(tr(ctx, 'msg.block')),
          content: Text(tr(ctx, 'msg.block_body')),
          actions: [
            TextButton(onPressed: () => Navigator.of(ctx).pop(false), child: Text(tr(ctx, 'msg.cancel'))),
            FilledButton(key: const Key('block-confirm'), onPressed: () => Navigator.of(ctx).pop(true), child: Text(tr(ctx, 'msg.block'))),
          ],
        ),
      );
      if (ok != true || !mounted) return;
    }
    final r = await runAction(context, (api) => unblock ? api.delete('$base/block') : api.put('$base/block', const {}));
    if (r != null && mounted) setState(() => conv = r);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final accent = rgAccentText(context);
    final closed = conv?['status'] == 'closed';
    final blocked = conv?['blocked'] == true;
    final byMe = conv?['blocked_by_me'] == true;
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.title, overflow: TextOverflow.ellipsis),
        actions: [
          if (conv != null && conv!['type'] != 'support')
            PopupMenuButton<String>(
              key: const Key('chat-menu'),
              onSelected: (v) => v == 'report' ? _report() : _toggleBlock(),
              itemBuilder: (ctx) => [
                PopupMenuItem(value: 'report', child: Text(tr(ctx, 'msg.report'))),
                if (conv!['can_block'] == true) PopupMenuItem(value: 'block', child: Text(tr(ctx, byMe ? 'msg.unblock' : 'msg.block'))),
              ],
            ),
        ],
      ),
      body: Column(children: [
        if (conv?['phones_hidden'] == true)
          Container(
            width: double.infinity,
            margin: const EdgeInsets.fromLTRB(16, 0, 16, 8),
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(color: accent.withValues(alpha: .08), borderRadius: BorderRadius.circular(RafGoRadius.md)),
            child: Row(children: [Icon(Icons.lock_outline_rounded, size: 16, color: accent), const SizedBox(width: 6), Expanded(child: Text(tr(context, 'msg.phones_hidden'), style: theme.textTheme.bodySmall))]),
          ),
        if (error != null) Padding(padding: const EdgeInsets.all(8), child: Text(error!, style: TextStyle(color: theme.colorScheme.error))),
        Expanded(
          child: RefreshIndicator(
            onRefresh: _load,
            child: ListView.builder(
              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
              itemCount: items.length,
              itemBuilder: (context, i) {
                final m = items[i];
                final mine = m['mine'] == true;
                return Align(
                  alignment: mine ? AlignmentDirectional.centerEnd : AlignmentDirectional.centerStart,
                  child: Container(
                    constraints: BoxConstraints(maxWidth: MediaQuery.of(context).size.width * .78),
                    margin: const EdgeInsets.only(bottom: 8),
                    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                    decoration: BoxDecoration(
                      gradient: mine ? rgHeroGradient : null,
                      color: mine ? null : theme.colorScheme.surface,
                      border: mine ? null : Border.all(color: theme.colorScheme.outline),
                      borderRadius: BorderRadiusDirectional.only(
                        topStart: const Radius.circular(18), topEnd: const Radius.circular(18),
                        bottomStart: Radius.circular(mine ? 18 : 4), bottomEnd: Radius.circular(mine ? 4 : 18)),
                    ),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      if (!mine && m['sender'] != null) Text(m['sender'] as String, style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: accent)),
                      if (m['body'] != null) Text(m['body'] as String, style: TextStyle(color: mine ? Colors.white : null)),
                      if (m['attachment'] != null) Text('📎 ${tr(context, 'msg.attachment')}', style: TextStyle(color: mine ? Colors.white : null)),
                      if (m['masked'] == true) Text(tr(context, 'msg.masked'), style: TextStyle(fontSize: 11, color: mine ? RafGoColors.brandTurquoise : theme.colorScheme.error)),
                      const SizedBox(height: 2),
                      Text(
                        '${baghdad(m['created_at'] as String).toIso8601String().substring(11, 16)}${mine && m['read'] == true ? ' · ${tr(context, 'msg.read')}' : ''}',
                        style: TextStyle(fontSize: 10, color: mine ? Colors.white70 : theme.textTheme.bodySmall?.color),
                      ),
                    ]),
                  ),
                );
              },
            ),
          ),
        ),
        SafeArea(
          top: false,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(12, 4, 12, 12),
            child: closed || blocked
                ? Text(tr(context, closed ? 'msg.closed' : byMe ? 'msg.blocked_by_me' : 'msg.blocked'), style: theme.textTheme.bodySmall)
                : Row(children: [
                    Expanded(child: TextField(key: const Key('chat-input'), controller: input, minLines: 1, maxLines: 4, decoration: InputDecoration(hintText: tr(context, 'msg.write')))),
                    const SizedBox(width: 8),
                    IconButton.filled(key: const Key('chat-send'), onPressed: busy ? null : _send, icon: const Icon(Icons.send_rounded), tooltip: tr(context, 'msg.send')),
                  ]),
          ),
        ),
      ]),
    );
  }
}
