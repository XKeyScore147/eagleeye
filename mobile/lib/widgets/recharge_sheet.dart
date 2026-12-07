import 'package:material_ui/material_ui.dart';
import 'package:razorpay_flutter/razorpay_flutter.dart';

import '../api/api_client.dart';
import '../api/models.dart';
import '../state/session.dart';
import '../theme.dart';
import 'common.dart';

String rupees(int paise) {
  final r = paise ~/ 100;
  final s = r.toString();
  // Indian grouping: 1,00,000
  if (s.length <= 3) return '₹$s';
  final last3 = s.substring(s.length - 3);
  var rest = s.substring(0, s.length - 3);
  final parts = <String>[];
  while (rest.length > 2) {
    parts.insert(0, rest.substring(rest.length - 2));
    rest = rest.substring(0, rest.length - 2);
  }
  if (rest.isNotEmpty) parts.insert(0, rest);
  return '₹${parts.join(',')},$last3';
}

/// Recharge inside the app with Razorpay's native checkout (UPI, cards, netbanking, wallets).
/// The server creates the order and verifies the payment signature before crediting the wallet.
/// Returns true when the wallet was credited.
Future<bool> showRechargeSheet(BuildContext context, WalletSummary wallet) async {
  final ok = await showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    backgroundColor: Ee.surface,
    shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(20))),
    builder: (_) => _RechargeSheet(wallet: wallet),
  );
  return ok == true;
}

class _RechargeSheet extends StatefulWidget {
  const _RechargeSheet({required this.wallet});
  final WalletSummary wallet;
  @override
  State<_RechargeSheet> createState() => _RechargeSheetState();
}

class _RechargeSheetState extends State<_RechargeSheet> {
  final _razorpay = Razorpay();
  final _custom = TextEditingController();
  late int _amount;
  bool _busy = false;
  String? _error;
  int? _rechargeId;

  @override
  void initState() {
    super.initState();
    final presets = widget.wallet.rechargePresets;
    _amount = presets.length > 1 ? presets[1] : (presets.isNotEmpty ? presets.first : widget.wallet.rechargeMinPaise);
    _razorpay.on(Razorpay.EVENT_PAYMENT_SUCCESS, _onSuccess);
    _razorpay.on(Razorpay.EVENT_PAYMENT_ERROR, _onError);
    _razorpay.on(Razorpay.EVENT_EXTERNAL_WALLET, (_) {});
  }

  @override
  void dispose() {
    _razorpay.clear();
    _custom.dispose();
    super.dispose();
  }

  ApiClient get _api => SessionScope.read(context).api;

  Future<void> _pay() async {
    final min = widget.wallet.rechargeMinPaise, max = widget.wallet.rechargeMaxPaise;
    if (_amount < min || _amount > max) {
      setState(() => _error = 'Enter an amount between ${rupees(min)} and ${rupees(max)}.');
      return;
    }
    FocusScope.of(context).unfocus();
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final res = await _api.post('/web/recharges', {'amount_paise': _amount});
      final d = Map<String, dynamic>.from(res['data'] as Map);
      _rechargeId = (d['recharge_id'] as num).toInt();
      if (d['mode'] == 'fake') {
        await _simulate();
        return;
      }
      final prefill = Map<String, dynamic>.from((d['prefill'] as Map?) ?? {});
      _razorpay.open({
        'key': d['key_id'],
        'order_id': d['order_id'],
        'amount': _amount,
        'currency': d['currency'] ?? 'INR',
        'name': d['name'] ?? 'EagleEye',
        'description': d['description'] ?? 'Wallet recharge',
        'prefill': {'name': prefill['name'], 'email': prefill['email'], 'contact': prefill['contact']},
        'theme': {'color': '#00E7F0'},
        'retry': {'enabled': true, 'max_count': 3},
      });
      // Razorpay's screen is now open; _onSuccess / _onError continue from here.
    } catch (e) {
      setState(() {
        _busy = false;
        _error = errorText(e);
      });
    }
  }

  /// Server is in Simulator mode (no Razorpay keys yet): stand in for the checkout.
  Future<void> _simulate() async {
    final outcome = await showDialog<String>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Payment simulator'),
        content: Text('Razorpay is in simulator mode on the server, so no money moves. Pay ${rupees(_amount)}?'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, 'failed'), child: const Text('Fail payment')),
          FilledButton(onPressed: () => Navigator.pop(ctx, 'captured'), child: const Text('Pay')),
        ],
      ),
    );
    if (outcome == null) {
      setState(() => _busy = false);
      return;
    }
    try {
      final p = await _api.post('/web/recharges/$_rechargeId/simulate', {'outcome': outcome});
      if (outcome == 'failed') {
        setState(() {
          _busy = false;
          _error = 'The payment failed. No money was taken.';
        });
        return;
      }
      await _confirm(p['razorpay_order_id'].toString(), p['razorpay_payment_id'].toString(), p['razorpay_signature'].toString());
    } catch (e) {
      setState(() {
        _busy = false;
        _error = errorText(e);
      });
    }
  }

  void _onSuccess(PaymentSuccessResponse r) {
    _confirm(r.orderId ?? '', r.paymentId ?? '', r.signature ?? '');
  }

  void _onError(PaymentFailureResponse r) {
    if (!mounted) return;
    setState(() {
      _busy = false;
      _error = r.code == Razorpay.PAYMENT_CANCELLED ? 'Payment cancelled. No money was taken.' : (r.message?.isNotEmpty == true ? 'Payment failed: ${r.message}' : 'The payment failed. No money was taken.');
    });
  }

  Future<void> _confirm(String orderId, String paymentId, String signature) async {
    try {
      final res = await _api.post('/web/recharges/$_rechargeId/confirm', {'razorpay_order_id': orderId, 'razorpay_payment_id': paymentId, 'razorpay_signature': signature});
      final status = res['data']?['status']?.toString();
      if (!mounted) return;
      final messenger = ScaffoldMessenger.of(context);
      Navigator.pop(context, true);
      messenger.showSnackBar(SnackBar(content: Text(status == 'paid' ? '${rupees(_amount)} added to your wallet.' : 'Payment received. Your wallet updates in a moment.')));
    } on ApiException catch (e) {
      // The webhook still credits a captured payment if this call fails (e.g. network drop).
      if (mounted) {
        setState(() {
          _busy = false;
          _error = '${e.message} If money was taken, your wallet is credited automatically within a few minutes.';
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _busy = false;
          _error = 'Could not confirm the payment. If money was taken, your wallet is credited automatically within a few minutes.';
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final presets = widget.wallet.rechargePresets;
    return Padding(
      padding: EdgeInsets.fromLTRB(20, 0, 20, 20 + MediaQuery.viewInsetsOf(context).bottom),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('Recharge wallet', style: Ee.display(20)),
        const SizedBox(height: 4),
        Text('Balance ${widget.wallet.available.formatted}', style: const TextStyle(color: Ee.muted)),
        const SizedBox(height: 18),
        if (_error != null) ...[Notice(message: _error!), const SizedBox(height: 14)],
        Wrap(spacing: 10, runSpacing: 10, children: [
          for (final p in presets)
            _AmountButton(
              label: rupees(p),
              selected: _amount == p && _custom.text.isEmpty,
              onTap: _busy
                  ? null
                  : () => setState(() {
                        _amount = p;
                        _custom.clear();
                      }),
            ),
        ]),
        const SizedBox(height: 14),
        TextField(
          controller: _custom,
          enabled: !_busy,
          keyboardType: TextInputType.number,
          decoration: InputDecoration(labelText: 'Or enter an amount', prefixText: '₹ ', helperText: 'Between ${rupees(widget.wallet.rechargeMinPaise)} and ${rupees(widget.wallet.rechargeMaxPaise)}'),
          onChanged: (v) => setState(() => _amount = ((int.tryParse(v.replaceAll(RegExp(r'[^0-9]'), '')) ?? 0) * 100)),
        ),
        const SizedBox(height: 18),
        BusyButton(label: 'Pay ${rupees(_amount)}', icon: Icons.lock_outline, busy: _busy, onPressed: _amount > 0 ? _pay : null),
        const SizedBox(height: 10),
        const Row(mainAxisAlignment: MainAxisAlignment.center, children: [
          Icon(Icons.verified_user_outlined, size: 14, color: Ee.muted),
          SizedBox(width: 6),
          Flexible(child: Text('Secured by Razorpay · UPI, cards, netbanking, wallets', style: TextStyle(color: Ee.muted, fontSize: 12))),
        ]),
      ]),
    );
  }
}

class _AmountButton extends StatelessWidget {
  const _AmountButton({required this.label, required this.selected, required this.onTap});
  final String label;
  final bool selected;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) => Semantics(
        button: true,
        selected: selected,
        child: Material(
          color: selected ? Ee.cyan : Ee.raised,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10), side: BorderSide(color: selected ? Ee.cyan : Ee.border)),
          child: InkWell(
            onTap: onTap,
            borderRadius: BorderRadius.circular(10),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 12),
              child: Text(label, style: TextStyle(color: selected ? Ee.ink : Ee.text, fontWeight: FontWeight.w700, fontSize: 15)),
            ),
          ),
        ),
      );
}
