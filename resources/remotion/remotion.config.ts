import { Config } from '@remotion/cli/config';

// VPS-friendly defaults — keeps single-worker memory bounded and avoids
// burning a queue worker for >2 minutes on a 15s clip.
Config.setConcurrency(1);
Config.setVideoImageFormat('jpeg');
Config.setOverwriteOutput(true);
Config.setChromiumHeadlessMode(true);
// Chromium flags needed when running as root inside CyberPanel/OLS.
Config.setChromiumDisableWebSecurity(false);
Config.setChromiumIgnoreCertificateErrors(false);
