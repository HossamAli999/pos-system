import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/auth/session.dart';
import '../../core/config.dart';
import '../../core/l10n/strings.dart';
import '../../core/widgets/motion.dart';
import '../../core/widgets/common.dart';

class LoginScreen extends ConsumerStatefulWidget {
  const LoginScreen({super.key});

  @override
  ConsumerState<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends ConsumerState<LoginScreen> {
  final _form = GlobalKey<FormState>();
  late final _server = TextEditingController(text: ref.read(sessionProvider).value?.baseUrl ?? '');
  final _username = TextEditingController();
  final _password = TextEditingController();
  bool _busy = false;
  bool _obscure = true;

  bool get _serverFixed => kDefaultBaseUrl.isNotEmpty;

  Future<void> _submit() async {
    if (!_form.currentState!.validate()) return;
    setState(() => _busy = true);
    try {
      await ref.read(sessionProvider.notifier).signIn(
            baseUrl: _serverFixed ? kDefaultBaseUrl : _server.text,
            username: _username.text.trim(),
            password: _password.text,
          );
    } catch (e) {
      if (mounted) showError(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final settings = ref.watch(settingsProvider);
    String? required(String? v) => (v ?? '').trim().isEmpty ? context.tr('required') : null;

    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Form(
                key: _form,
                child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  Align(
                    alignment: AlignmentDirectional.centerEnd,
                    child: TextButton(
                      onPressed: () => ref
                          .read(settingsProvider.notifier)
                          .setLocale(Locale(settings.locale.languageCode == 'ar' ? 'en' : 'ar')),
                      child: Text(settings.locale.languageCode == 'ar' ? 'English' : 'العربية'),
                    ),
                  ),
                  const SizedBox(height: 12),
                  FadeSlideIn(
                    child: Center(
                      child: Image.asset(
                        Theme.of(context).brightness == Brightness.dark ? 'assets/brand/masar-logo-on-dark.png' : 'assets/brand/masar-logo.png',
                        height: 124,
                        semanticLabel: context.tr('app_name'),
                      ),
                    ),
                  ),
                  const SizedBox(height: 18),
                  FadeSlideIn(
                    index: 1,
                    child: Text(context.tr('sign_in_title'),
                        textAlign: TextAlign.center,
                        style: Theme.of(context).textTheme.titleMedium?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant)),
                  ),
                  const SizedBox(height: 26),
                  if (!_serverFixed) ...[
                    TextFormField(
                      controller: _server,
                      keyboardType: TextInputType.url,
                      textDirection: TextDirection.ltr,
                      autocorrect: false,
                      decoration: InputDecoration(
                        labelText: context.tr('server'),
                        hintText: context.tr('server_hint'),
                        prefixIcon: const Icon(Icons.dns_outlined),
                      ),
                      validator: required,
                    ),
                    const SizedBox(height: 14),
                  ],
                  TextFormField(
                    controller: _username,
                    autocorrect: false,
                    textInputAction: TextInputAction.next,
                    decoration: InputDecoration(labelText: context.tr('username'), prefixIcon: const Icon(Icons.person_outline)),
                    validator: required,
                  ),
                  const SizedBox(height: 14),
                  TextFormField(
                    controller: _password,
                    obscureText: _obscure,
                    onFieldSubmitted: (_) => _submit(),
                    decoration: InputDecoration(
                      labelText: context.tr('password'),
                      prefixIcon: const Icon(Icons.lock_outline),
                      suffixIcon: IconButton(
                        icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined),
                        onPressed: () => setState(() => _obscure = !_obscure),
                      ),
                    ),
                    validator: required,
                  ),
                  const SizedBox(height: 24),
                  FilledButton(
                    onPressed: _busy ? null : _submit,
                    child: _busy
                        ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.white))
                        : Text(context.tr('sign_in')),
                  ),
                ]),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
