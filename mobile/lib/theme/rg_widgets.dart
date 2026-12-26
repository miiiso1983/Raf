import 'package:material_ui/material_ui.dart';

import 'rafgo_tokens.dart';

/// Shared building blocks of the Soft Field design (ADR-076, builds on ADR-055): soft white highlight
/// cards, tinted icon tiles, section headers and the brand mark. Brand colours only; fonts come from the theme.

/// Accent colour that stays readable on the current surface (teal 700 in light, turquoise in dark).
Color rgAccentText(BuildContext context) => Theme.of(context).brightness == Brightness.light ? RafGoLightPalette.accentText : RafGoDarkPalette.accentText;

/// Soft ambient elevation shared by Soft Field cards.
List<BoxShadow> rgSoftShadow(BuildContext context) => [
  BoxShadow(
    color: Theme.of(context).brightness == Brightness.light ? const Color(0x0F0B1726) : const Color(0x59000000),
    blurRadius: 16,
    spreadRadius: -2,
    offset: const Offset(0, 4),
  ),
];

/// Flat brand navy, kept as a gradient type for the sign-in header and own chat bubbles (no colour ramp in Soft Field).
const rgHeroGradient = LinearGradient(colors: [RafGoColors.brandNavy, RafGoColors.brandNavy]);

/// The main highlight of a screen: a large white (navy in dark mode) card with 24px corners and soft shadow.
class RgHeroCard extends StatelessWidget {
  const RgHeroCard({super.key, required this.child, this.padding = const EdgeInsets.all(20)});
  final Widget child;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      decoration: BoxDecoration(color: scheme.surface, borderRadius: BorderRadius.circular(RafGoRadius.cardLg), boxShadow: rgSoftShadow(context)),
      padding: padding,
      child: DefaultTextStyle.merge(
        style: TextStyle(color: scheme.onSurface),
        child: IconTheme.merge(
          data: IconThemeData(color: rgAccentText(context)),
          child: child,
        ),
      ),
    );
  }
}

/// Rounded square with a tinted background holding an icon.
class RgIconTile extends StatelessWidget {
  const RgIconTile(this.icon, {super.key, this.color, this.size = 44});
  final IconData icon;
  final Color? color;
  final double size;

  @override
  Widget build(BuildContext context) {
    final c = color ?? rgAccentText(context);
    final bg = color == null ? Theme.of(context).colorScheme.primaryContainer : c.withValues(alpha: .12);
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(size * .32)),
      child: Icon(icon, color: c, size: size * .5),
    );
  }
}

/// Bold section title with an optional trailing action.
class RgSectionHeader extends StatelessWidget {
  const RgSectionHeader(this.title, {super.key, this.trailing});
  final String title;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(top: 8, bottom: 10),
      child: Row(
        children: [
          Expanded(
            child: Text(title, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
          ),
          ?trailing,
        ],
      ),
    );
  }
}

/// Small pill with an icon and a label, for task metadata.
class RgMetaPill extends StatelessWidget {
  const RgMetaPill(this.icon, this.label, {super.key, this.color});
  final IconData icon;
  final String label;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final c = color ?? theme.textTheme.bodySmall?.color ?? theme.colorScheme.onSurface;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(color: c.withValues(alpha: .08), borderRadius: BorderRadius.circular(RafGoRadius.pill)),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 14, color: c),
          const SizedBox(width: 4),
          Text(
            label,
            style: theme.textTheme.labelSmall?.copyWith(color: c, fontWeight: FontWeight.w700),
          ),
        ],
      ),
    );
  }
}

/// RafGo mark: navy square with a turquoise R (turquoise square on dark backgrounds) + wordmark (always LTR).
class RgBrandMark extends StatelessWidget {
  const RgBrandMark({super.key, this.onDark = false, this.size = 28});
  final bool onDark;
  final double size;

  @override
  Widget build(BuildContext context) {
    final go = onDark ? RafGoColors.brandTurquoise : rgAccentText(context);
    return Directionality(
      textDirection: TextDirection.ltr,
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            width: size * 1.3,
            height: size * 1.3,
            alignment: Alignment.center,
            decoration: BoxDecoration(borderRadius: BorderRadius.circular(size * .4), color: onDark ? RafGoColors.brandTurquoise : RafGoColors.brandNavy),
            child: Text(
              'R',
              style: TextStyle(fontWeight: FontWeight.w800, fontSize: size * .7, color: onDark ? RafGoColors.brandNavy : RafGoColors.brandTurquoise),
            ),
          ),
          SizedBox(width: size * .4),
          Text.rich(
            TextSpan(
              children: [
                TextSpan(
                  text: 'Raf',
                  style: TextStyle(color: onDark ? Colors.white : Theme.of(context).colorScheme.onSurface),
                ),
                TextSpan(
                  text: 'Go',
                  style: TextStyle(color: go),
                ),
              ],
            ),
            style: TextStyle(fontSize: size, fontWeight: FontWeight.w800),
          ),
        ],
      ),
    );
  }
}

/// Soft Field tones for status badges and stat tiles. Each pairs a container fill with readable text.
enum RgTone { accent, success, warning, danger, info, neutral }

({Color bg, Color fg}) rgToneColors(BuildContext context, RgTone tone) {
  final light = Theme.of(context).brightness == Brightness.light;
  final scheme = Theme.of(context).colorScheme;
  return switch (tone) {
    RgTone.accent => (bg: scheme.primaryContainer, fg: scheme.onPrimaryContainer),
    RgTone.success =>
      light
          ? (bg: RafGoLightPalette.successContainer, fg: RafGoLightPalette.onSuccessContainer)
          : (bg: RafGoDarkPalette.successContainer, fg: RafGoDarkPalette.onSuccessContainer),
    RgTone.warning =>
      light
          ? (bg: RafGoLightPalette.warningContainer, fg: RafGoLightPalette.onWarningContainer)
          : (bg: RafGoDarkPalette.warningContainer, fg: RafGoDarkPalette.onWarningContainer),
    RgTone.danger => (bg: scheme.errorContainer, fg: scheme.onErrorContainer),
    RgTone.info =>
      light
          ? (bg: RafGoLightPalette.infoContainer, fg: RafGoLightPalette.onInfoContainer)
          : (bg: RafGoDarkPalette.infoContainer, fg: RafGoDarkPalette.onInfoContainer),
    RgTone.neutral => (bg: scheme.surfaceContainerHigh, fg: scheme.onSurfaceVariant),
  };
}

/// Pill badge with an icon and a label, always paired so status never relies on colour alone.
class RgBadge extends StatelessWidget {
  const RgBadge(this.label, {super.key, this.icon, this.tone = RgTone.neutral});
  final String label;
  final IconData? icon;
  final RgTone tone;

  @override
  Widget build(BuildContext context) {
    final c = rgToneColors(context, tone);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(color: c.bg, borderRadius: BorderRadius.circular(RafGoRadius.pill)),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (icon != null) ...[Icon(icon, size: 15, color: c.fg), const SizedBox(width: 4)],
          Flexible(
            child: Text(
              label,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(color: c.fg, fontSize: 12, fontWeight: FontWeight.w700),
            ),
          ),
        ],
      ),
    );
  }
}

/// Numbers in Inter with tabular figures (Soft Field), Arabic currency falls back to Almarai.
TextStyle rgNumStyle(TextStyle? base, {double? size, FontWeight weight = FontWeight.w700, Color? color}) => (base ?? const TextStyle()).copyWith(
  fontFamily: RafGoType.fontEn,
  fontFamilyFallback: const [RafGoType.fontAr],
  fontFeatures: const [FontFeature.tabularFigures()],
  fontSize: size,
  fontWeight: weight,
  color: color,
);

/// Horizontal row of filter pills; the selected one is filled with the teal accent.
class RgFilterChips<T> extends StatelessWidget {
  const RgFilterChips({super.key, required this.options, required this.selected, required this.onSelected});
  final List<(T, String)> options;
  final T selected;
  final ValueChanged<T> onSelected;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final light = Theme.of(context).brightness == Brightness.light;
    final on = light ? RafGoColors.derivedTeal700 : RafGoColors.brandTeal;
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: Row(
        children: [
          for (final (value, label) in options)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 8),
              child: Material(
                color: value == selected ? on : scheme.surface,
                shape: const StadiumBorder(),
                child: InkWell(
                  key: Key('chip-$value'),
                  customBorder: const StadiumBorder(),
                  onTap: () => onSelected(value),
                  child: Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                    child: Text(
                      label,
                      style: TextStyle(fontSize: 13, fontWeight: FontWeight.w700, color: value == selected ? Colors.white : scheme.onSurfaceVariant),
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}

/// Small stat tile: tinted icon, big number, short label.
class RgStatTile extends StatelessWidget {
  const RgStatTile({super.key, required this.icon, required this.value, required this.label, this.tone = RgTone.accent});
  final IconData icon;
  final String value;
  final String label;
  final RgTone tone;

  @override
  Widget build(BuildContext context) {
    final c = rgToneColors(context, tone);
    final theme = Theme.of(context);
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              width: 36,
              height: 36,
              decoration: BoxDecoration(color: c.bg, borderRadius: BorderRadius.circular(12)),
              child: Icon(icon, size: 20, color: tone == RgTone.accent ? rgAccentText(context) : c.fg),
            ),
            const SizedBox(height: 10),
            FittedBox(
              fit: BoxFit.scaleDown,
              alignment: AlignmentDirectional.centerStart,
              child: Text(value, style: rgNumStyle(theme.textTheme.headlineSmall, size: 26)),
            ),
            Text(
              label,
              style: theme.textTheme.bodySmall?.copyWith(fontWeight: FontWeight.w700),
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
            ),
          ],
        ),
      ),
    );
  }
}
