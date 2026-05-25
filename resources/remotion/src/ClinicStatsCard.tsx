import {
  AbsoluteFill,
  interpolate,
  spring,
  useCurrentFrame,
  useVideoConfig,
  Sequence,
  Img,
} from 'remotion';
import { z } from 'remotion';

/**
 * ClinicStatsCard — branded vertical (1080x1920) template for IG Reels / TikTok / Shorts.
 *
 * Sections (30fps, 15s total = 450 frames):
 *   0-60   (2s)  Logo fade+scale intro, business name slides up
 *   60-120 (2s)  Tagline slides in from right
 *   120-360 (8s) Stats cards animate in sequentially with counter easing
 *   360-450 (3s) Roman Urdu subtitle pulses + soft CTA at bottom
 */

export const clinicStatsSchema = z.object({
  businessName: z.string(),
  tagline: z.string(),
  stats: z.array(z.object({
    label: z.string(),
    value: z.string(),
  })).min(1).max(4),
  subtitleUrdu: z.string(),
  ctaText: z.string(),
  logoUrl: z.string().nullable(),
  // Hex colors — palette varies per business
  primaryColor: z.string(),
  accentColor: z.string(),
  backgroundColor: z.string(),
});

export type ClinicStatsProps = z.infer<typeof clinicStatsSchema>;

export const defaultClinicStatsProps: ClinicStatsProps = {
  businessName: 'Aviva Healthcare',
  tagline: 'Comprehensive care under one roof',
  stats: [
    { label: 'Services', value: '15+' },
    { label: 'On-site labs', value: '24/7' },
    { label: 'In-house pharmacy', value: 'Yes' },
  ],
  subtitleUrdu: 'Aap ki sehat, hamari zimmedari',
  ctaText: 'Visit AvivaHealthcare.org',
  logoUrl: null,
  primaryColor: '#0d9488',  // teal-600
  accentColor: '#10b981',   // emerald-500
  backgroundColor: '#0f172a', // slate-900
};

export const ClinicStatsCard: React.FC<ClinicStatsProps> = (props) => {
  const { fps } = useVideoConfig();

  return (
    <AbsoluteFill style={{ backgroundColor: props.backgroundColor, fontFamily: 'sans-serif' }}>
      {/* Subtle radial glow backdrop */}
      <AbsoluteFill style={{
        background: `radial-gradient(circle at 50% 35%, ${props.primaryColor}33 0%, transparent 60%)`,
      }} />

      <Sequence from={0} durationInFrames={120}>
        <Intro {...props} fps={fps} />
      </Sequence>

      <Sequence from={60} durationInFrames={60}>
        <Tagline {...props} fps={fps} />
      </Sequence>

      <Sequence from={120} durationInFrames={240}>
        <StatsBlock {...props} fps={fps} />
      </Sequence>

      <Sequence from={360} durationInFrames={90}>
        <UrduSubtitle {...props} fps={fps} />
      </Sequence>

      {/* CTA stays on for last 5s */}
      <Sequence from={300} durationInFrames={150}>
        <Cta {...props} fps={fps} />
      </Sequence>
    </AbsoluteFill>
  );
};

// ────────────────────────────────────────────────────────────────────────────

const Intro: React.FC<ClinicStatsProps & { fps: number }> = ({ businessName, primaryColor, logoUrl, fps }) => {
  const frame = useCurrentFrame();
  const scale = spring({ frame, fps, config: { damping: 12, stiffness: 80 } });
  const opacity = interpolate(frame, [0, 20], [0, 1], { extrapolateRight: 'clamp' });
  const nameY = interpolate(frame, [30, 60], [60, 0], { extrapolateRight: 'clamp', extrapolateLeft: 'clamp' });
  const nameOpacity = interpolate(frame, [30, 60], [0, 1], { extrapolateRight: 'clamp', extrapolateLeft: 'clamp' });

  return (
    <AbsoluteFill style={{ alignItems: 'center', justifyContent: 'flex-start', paddingTop: 280 }}>
      {logoUrl ? (
        <Img src={logoUrl} style={{ width: 280, height: 280, opacity, transform: `scale(${scale})`, objectFit: 'contain' }} />
      ) : (
        <div style={{
          width: 220, height: 220, borderRadius: '50%',
          background: `linear-gradient(135deg, ${primaryColor}, ${primaryColor}99)`,
          opacity, transform: `scale(${scale})`,
          display: 'flex', alignItems: 'center', justifyContent: 'center',
          fontSize: 96, color: 'white', fontWeight: 700,
        }}>
          {businessName.charAt(0)}
        </div>
      )}
      <div style={{
        marginTop: 60,
        color: 'white',
        fontSize: 84,
        fontWeight: 800,
        letterSpacing: -1,
        opacity: nameOpacity,
        transform: `translateY(${nameY}px)`,
        textAlign: 'center',
        padding: '0 60px',
      }}>
        {businessName}
      </div>
    </AbsoluteFill>
  );
};

const Tagline: React.FC<ClinicStatsProps & { fps: number }> = ({ tagline, accentColor, fps }) => {
  const frame = useCurrentFrame();
  const x = spring({ frame, fps, config: { damping: 15, stiffness: 60 }, durationInFrames: 30 });
  const translateX = interpolate(x, [0, 1], [200, 0]);
  const opacity = interpolate(frame, [0, 15], [0, 1], { extrapolateRight: 'clamp' });

  return (
    <AbsoluteFill style={{ alignItems: 'center', justifyContent: 'center', paddingTop: 200 }}>
      <div style={{
        color: accentColor,
        fontSize: 44,
        fontWeight: 500,
        opacity,
        transform: `translateX(${translateX}px)`,
        textAlign: 'center',
        padding: '0 80px',
        maxWidth: 900,
      }}>
        {tagline}
      </div>
    </AbsoluteFill>
  );
};

const StatsBlock: React.FC<ClinicStatsProps & { fps: number }> = ({ stats, primaryColor, accentColor, fps }) => {
  const frame = useCurrentFrame();
  // Each stat staggers in 30 frames apart
  return (
    <AbsoluteFill style={{ alignItems: 'center', justifyContent: 'center', flexDirection: 'column', gap: 40 }}>
      {stats.map((stat, i) => {
        const startFrame = i * 30;
        const localFrame = frame - startFrame;
        if (localFrame < 0) return null;
        const opacity = interpolate(localFrame, [0, 20], [0, 1], { extrapolateRight: 'clamp' });
        const y = interpolate(localFrame, [0, 25], [40, 0], { extrapolateRight: 'clamp' });
        const valueScale = spring({ frame: localFrame, fps, config: { damping: 10, stiffness: 100 } });

        return (
          <div key={i} style={{
            opacity,
            transform: `translateY(${y}px)`,
            background: 'rgba(255,255,255,0.06)',
            border: `2px solid ${primaryColor}66`,
            borderRadius: 32,
            padding: '40px 80px',
            width: 800,
            textAlign: 'center',
            backdropFilter: 'blur(20px)',
          }}>
            <div style={{
              color: accentColor,
              fontSize: 110,
              fontWeight: 900,
              lineHeight: 1,
              transform: `scale(${valueScale})`,
            }}>
              {stat.value}
            </div>
            <div style={{
              color: 'white',
              fontSize: 38,
              fontWeight: 500,
              marginTop: 16,
              opacity: 0.85,
            }}>
              {stat.label}
            </div>
          </div>
        );
      })}
    </AbsoluteFill>
  );
};

const UrduSubtitle: React.FC<ClinicStatsProps & { fps: number }> = ({ subtitleUrdu, accentColor, fps }) => {
  const frame = useCurrentFrame();
  const opacity = interpolate(frame, [0, 20], [0, 1], { extrapolateRight: 'clamp' });
  // Soft pulse — subtle, every 60 frames
  const pulse = 1 + 0.03 * Math.sin((frame / 60) * Math.PI * 2);

  return (
    <AbsoluteFill style={{ alignItems: 'center', justifyContent: 'center' }}>
      <div style={{
        color: 'white',
        fontSize: 56,
        fontWeight: 700,
        fontStyle: 'italic',
        opacity,
        transform: `scale(${pulse})`,
        textAlign: 'center',
        padding: '0 80px',
        textShadow: `0 0 40px ${accentColor}88`,
      }}>
        {subtitleUrdu}
      </div>
    </AbsoluteFill>
  );
};

const Cta: React.FC<ClinicStatsProps & { fps: number }> = ({ ctaText, primaryColor, fps }) => {
  const frame = useCurrentFrame();
  const opacity = interpolate(frame, [0, 20], [0, 1], { extrapolateRight: 'clamp' });

  return (
    <AbsoluteFill style={{ alignItems: 'center', justifyContent: 'flex-end', paddingBottom: 180 }}>
      <div style={{
        opacity,
        background: primaryColor,
        color: 'white',
        fontSize: 38,
        fontWeight: 700,
        padding: '24px 64px',
        borderRadius: 9999,
        boxShadow: `0 16px 48px ${primaryColor}66`,
      }}>
        {ctaText}
      </div>
    </AbsoluteFill>
  );
};
