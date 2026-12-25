import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:webview_flutter/webview_flutter.dart';

import '../../core/auth/session.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/common.dart';

/// A portal page that has no screen of its own in the app yet: the page
/// itself, signed in through a one-time link, without the portal's header
/// and sidebar.
class PortalScreen extends ConsumerStatefulWidget {
  const PortalScreen({super.key, required this.path, this.title});
  final String path;
  final String? title;

  @override
  ConsumerState<PortalScreen> createState() => _PortalScreenState();
}

class _PortalScreenState extends ConsumerState<PortalScreen> {
  WebViewController? _controller;
  String? _url;
  Object? _error;
  int _progress = 0;
  String? _pageTitle;

  @override
  void initState() {
    super.initState();
    _start();
  }

  Future<void> _start() async {
    setState(() => _error = null);
    try {
      final res = await ref.read(apiProvider).post('/auth/web-link', {'path': widget.path});
      final url = '${res['url']}';
      if (kIsWeb) {
        setState(() => _url = url);
        return;
      }
      final c = WebViewController()
        ..setJavaScriptMode(JavaScriptMode.unrestricted)
        ..setNavigationDelegate(NavigationDelegate(
          onProgress: (p) => mounted ? setState(() => _progress = p) : null,
          onPageFinished: (_) async {
            final t = await _controller?.getTitle();
            if (mounted) setState(() => _pageTitle = t);
          },
        ))
        ..loadRequest(Uri.parse(url));
      setState(() => _controller = c);
    } catch (e) {
      setState(() => _error = e);
    }
  }

  @override
  Widget build(BuildContext context) {
    final title = widget.title ?? _pageTitle?.split('-').first.trim() ?? '';
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        final nav = Navigator.of(context);
        if (_controller != null && await _controller!.canGoBack()) {
          await _controller!.goBack();
        } else {
          nav.pop();
        }
      },
      child: Scaffold(
        appBar: AppBar(
          title: Text(title, overflow: TextOverflow.ellipsis),
          actions: [
            if (_controller != null) IconButton(icon: const Icon(Icons.refresh), onPressed: () => _controller!.reload()),
          ],
          bottom: _controller != null && _progress < 100
              ? PreferredSize(preferredSize: const Size.fromHeight(2), child: LinearProgressIndicator(value: _progress / 100))
              : null,
        ),
        body: _error != null
            ? ErrorView(error: _error!, onRetry: _start)
            : kIsWeb
                ? _url == null
                    ? const Center(child: CircularProgressIndicator())
                    : EmptyState(
                        icon: Icons.open_in_new,
                        message: context.tr('opens_in_browser'),
                        action: FilledButton.icon(
                          onPressed: () => launchUrl(Uri.parse(_url!), webOnlyWindowName: '_blank'),
                          icon: const Icon(Icons.open_in_new),
                          label: Text(context.tr('open_in_browser')),
                        ),
                      )
                : _controller == null
                    ? const Center(child: CircularProgressIndicator())
                    : WebViewWidget(controller: _controller!),
      ),
    );
  }
}
