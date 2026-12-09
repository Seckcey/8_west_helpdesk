export function verificationTarget(variable, value) {
  const refusal = {
    error: `${variable} must be an absolute HTTP or HTTPS origin without credentials, a path, ` +
      'a query, a fragment or a trailing slash. Production sites are refused. Use a local or disposable test copy.',
  };

  // Check the original spelling because URL parsing can erase an explicit slash or empty userinfo.
  const bareOrigin = /^https?:\/\/[^/\\?#@\s\x00-\x1f\x7f]+$/i;
  if (typeof value !== 'string' || !bareOrigin.test(value)) return refusal;

  let url;
  try {
    url = new URL(value);
  } catch {
    return refusal;
  }
  const hostname = url.hostname.toLowerCase().replace(/\.+$/, '');
  if (hostname === '8westit.com' || hostname.endsWith('.8westit.com')) return refusal;
  return { origin: url.origin };
}
