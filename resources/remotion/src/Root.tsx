import { Composition } from 'remotion';
import { ClinicStatsCard, clinicStatsSchema, defaultClinicStatsProps } from './ClinicStatsCard';

const FPS = 30;
const DURATION_SECONDS = 15;

export const RemotionRoot: React.FC = () => {
  return (
    <>
      <Composition
        id="ClinicStatsCard"
        component={ClinicStatsCard}
        durationInFrames={FPS * DURATION_SECONDS}
        fps={FPS}
        width={1080}
        height={1920}
        schema={clinicStatsSchema}
        defaultProps={defaultClinicStatsProps}
      />
    </>
  );
};
