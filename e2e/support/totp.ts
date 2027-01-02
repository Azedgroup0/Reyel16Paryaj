import { createHmac } from 'node:crypto';

const PERIOD_MS = 30_000;
const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function base32Decode(secret: string): Buffer {
  let bits = '';
  for (const char of secret.replace(/=+$/, '').toUpperCase()) bits += BASE32.indexOf(char).toString(2).padStart(5, '0');
  const bytes: number[] = [];
  for (let i = 0; i + 8 <= bits.length; i += 8) bytes.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(bytes);
}

/** Code à 6 chiffres de l'application d'authentification (RFC 6238 : SHA-1, pas de 30 s), comme IdentityAccess\Totp. */
function codeAt(secret: string, step: number): string {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(step));
  const hash = createHmac('sha1', base32Decode(secret)).update(counter).digest();
  const offset = hash[hash.length - 1] & 0xf;
  const value = ((hash[offset] & 0x7f) << 24) | (hash[offset + 1] << 16) | (hash[offset + 2] << 8) | hash[offset + 3];
  return String(value % 1_000_000).padStart(6, '0');
}

const lastStep = new Map<string, number>();

/**
 * Code MFA valable maintenant, à l'heure réelle (pas celle du navigateur, que le test peut avancer). Le serveur
 * n'accepte un code qu'une fois par pas de 30 s (anti-rejeu) : pour une deuxième connexion, attend le pas suivant.
 */
export async function freshTotp(secret: string): Promise<string> {
  let step = Math.floor(Date.now() / PERIOD_MS);
  while (step <= (lastStep.get(secret) ?? -1)) {
    await new Promise((resolve) => setTimeout(resolve, 1_000));
    step = Math.floor(Date.now() / PERIOD_MS);
  }
  lastStep.set(secret, step);
  return codeAt(secret, step);
}
