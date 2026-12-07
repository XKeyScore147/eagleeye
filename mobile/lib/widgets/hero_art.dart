import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../theme.dart';

/// Welcome-screen illustration: a radar sweep with the three things EagleEye checks
/// (people, businesses, vehicles) as found targets. Drawn in code, so it is sharp on
/// every iPhone and follows the app's colors.
class HeroArt extends StatefulWidget {
  const HeroArt({super.key});
  @override
  State<HeroArt> createState() => _HeroArtState();
}

class _HeroArtState extends State<HeroArt> with SingleTickerProviderStateMixin {
  late final AnimationController _sweep = AnimationController(vsync: this, duration: const Duration(seconds: 6));

  @override
  void initState() {
    super.initState();
    // Respect Reduce Motion: keep the sweep still.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted && !MediaQuery.of(context).disableAnimations) _sweep.repeat();
    });
  }

  @override
  void dispose() {
    _sweep.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: 'Illustration: a radar finding a person, a business and a vehicle',
      image: true,
      child: LayoutBuilder(builder: (context, c) {
        final size = math.min(c.maxWidth, c.maxHeight);
        final r = size / 2;
        Widget target(IconData icon, String label, double angleDeg, double dist) {
          final a = angleDeg * math.pi / 180;
          return Positioned(
            left: r + math.cos(a) * r * dist - 34,
            top: r + math.sin(a) * r * dist - 30,
            width: 68,
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              Container(
                width: 40,
                height: 40,
                decoration: BoxDecoration(
                  color: Ee.surface,
                  shape: BoxShape.circle,
                  border: Border.all(color: Ee.cyan, width: 1.5),
                  boxShadow: [BoxShadow(color: Ee.cyan.withValues(alpha: 0.35), blurRadius: 14)],
                ),
                child: Icon(icon, color: Ee.cyan, size: 20),
              ),
              const SizedBox(height: 4),
              Text(label, style: const TextStyle(color: Ee.muted, fontSize: 11.5)),
            ]),
          );
        }

        return Center(
          child: SizedBox(
            width: size,
            height: size,
            child: Stack(clipBehavior: Clip.none, children: [
              Positioned.fill(child: AnimatedBuilder(animation: _sweep, builder: (_, _) => CustomPaint(painter: _RadarPainter(_sweep.value)))),
              Center(
                child: Container(
                  width: size * 0.2,
                  height: size * 0.2,
                  decoration: BoxDecoration(color: Ee.raised, shape: BoxShape.circle, border: Border.all(color: Ee.cyan.withValues(alpha: 0.6))),
                  child: Icon(Icons.visibility_outlined, color: Ee.cyan, size: size * 0.1),
                ),
              ),
              target(Icons.person_outline, 'People', -120, 0.68),
              target(Icons.business_outlined, 'Business', -20, 0.74),
              target(Icons.directions_car_outlined, 'Vehicles', 105, 0.66),
            ]),
          ),
        );
      }),
    );
  }
}

class _RadarPainter extends CustomPainter {
  _RadarPainter(this.t);
  final double t;

  @override
  void paint(Canvas canvas, Size size) {
    final c = size.center(Offset.zero);
    final r = size.shortestSide / 2;
    final ring = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1
      ..color = Ee.border;
    for (final f in [0.35, 0.6, 0.85, 1.0]) {
      canvas.drawCircle(c, r * f, ring);
    }
    canvas.drawLine(c.translate(-r, 0), c.translate(r, 0), ring);
    canvas.drawLine(c.translate(0, -r), c.translate(0, r), ring);

    // The sweep: a cyan wedge fading behind the leading edge.
    final start = t * 2 * math.pi;
    final sweep = Paint()
      ..shader = SweepGradient(
        startAngle: 0,
        endAngle: math.pi / 2,
        colors: [Ee.cyan.withValues(alpha: 0), Ee.cyan.withValues(alpha: 0.28)],
        transform: GradientRotation(start - math.pi / 2),
      ).createShader(Rect.fromCircle(center: c, radius: r));
    canvas.drawArc(Rect.fromCircle(center: c, radius: r), start - math.pi / 2, math.pi / 2, true, sweep);
    final edge = Paint()
      ..color = Ee.cyan.withValues(alpha: 0.7)
      ..strokeWidth = 1.5;
    canvas.drawLine(c, c + Offset(math.cos(start), math.sin(start)) * r, edge);
  }

  @override
  bool shouldRepaint(_RadarPainter old) => old.t != t;
}
