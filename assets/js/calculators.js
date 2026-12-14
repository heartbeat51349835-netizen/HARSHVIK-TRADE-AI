/**
 * HARSHVIK AI - Validated Institutional Trading Calculators Suite
 * Exports pure mathematical functions for browser & Node unit verification.
 */

const HVCalculators = {
  positionSize({ accountBalance, riskPercent, entryPrice, stopLoss, contractSize = 100000, pipSize = 0.0001, pipValuePerLot = 10 }) {
    const balance = Number(accountBalance);
    const riskPct = Number(riskPercent);
    const entry = Number(entryPrice);
    const sl = Number(stopLoss);
    if (!(balance > 0) || !(riskPct > 0) || !(entry > 0) || !(sl > 0) || entry === sl) {
      throw new Error('Provide positive Account Balance, Risk %, and distinct Entry & Stop Loss.');
    }
    const monetaryRisk = balance * (riskPct / 100);
    const priceDistance = Math.abs(entry - sl);
    const positionUnits = monetaryRisk / priceDistance;
    const stopLossPips = pipSize > 0 ? priceDistance / pipSize : 0;
    const lotSize = (stopLossPips > 0 && pipValuePerLot > 0)
      ? monetaryRisk / (stopLossPips * pipValuePerLot)
      : positionUnits / contractSize;

    return {
      monetaryRisk: round2(monetaryRisk),
      priceDistance: round6(priceDistance),
      stopLossPips: round2(stopLossPips),
      positionUnits: round2(positionUnits),
      lotSize: round4(lotSize),
    };
  },

  riskReward({ entryPrice, stopLoss, takeProfit }) {
    const entry = Number(entryPrice);
    const sl = Number(stopLoss);
    const tp = Number(takeProfit);
    if (!(entry > 0) || !(sl > 0) || !(tp > 0) || entry === sl) {
      throw new Error('Provide valid Entry, Stop Loss, and Take Profit.');
    }
    const risk = Math.abs(entry - sl);
    const reward = Math.abs(tp - entry);
    const rr = reward / risk;
    const requiredWinRate = (1 / (1 + rr)) * 100;
    return {
      riskDistance: round6(risk),
      rewardDistance: round6(reward),
      rrRatio: round2(rr),
      breakevenWinRatePct: round2(requiredWinRate),
    };
  },

  profitLoss({ direction, entryPrice, exitPrice, units }) {
    const entry = Number(entryPrice);
    const exit = Number(exitPrice);
    const qty = Number(units);
    if (!(entry > 0) || !(exit > 0) || !(qty > 0)) {
      throw new Error('Provide valid Entry, Exit, and Units.');
    }
    const diff = direction === 'SHORT' ? (entry - exit) : (exit - entry);
    const pnl = diff * qty;
    const roiPct = ((diff / entry) * 100);
    return {
      pnl: round2(pnl),
      roiPct: round2(roiPct),
    };
  },

  pipCalculator({ lotSize, pipSize = 0.0001, contractSize = 100000, quoteToUsdRate = 1 }) {
    const lots = Number(lotSize);
    if (!(lots > 0)) throw new Error('Lot size must be positive.');
    const pipValueQuote = lots * contractSize * Number(pipSize);
    const pipValueAccount = pipValueQuote * Number(quoteToUsdRate);
    return {
      pipValueQuote: round4(pipValueQuote),
      pipValueAccount: round4(pipValueAccount),
    };
  },

  marginCalculator({ lotSize, contractSize = 100000, assetPrice, leverage }) {
    const lots = Number(lotSize);
    const price = Number(assetPrice);
    const lev = Number(leverage);
    if (!(lots > 0) || !(price > 0) || !(lev >= 1)) {
      throw new Error('Provide valid Lot Size, Price, and Leverage >= 1.');
    }
    const notional = lots * contractSize * price;
    const requiredMargin = notional / lev;
    return {
      notionalValue: round2(notional),
      requiredMargin: round2(requiredMargin),
    };
  },

  compoundInterest({ principal, monthlyReturnPct, months, monthlyContribution = 0 }) {
    let balance = Number(principal);
    const r = Number(monthlyReturnPct) / 100;
    const n = Math.min(240, Math.max(1, Math.floor(Number(months))));
    const contrib = Number(monthlyContribution);
    if (!(balance > 0)) throw new Error('Principal must be positive.');

    const timeline = [];
    for (let m = 1; m <= n; m++) {
      balance = (balance + contrib) * (1 + r);
      timeline.push({ month: m, balance: round2(balance) });
    }
    const totalContributed = Number(principal) + (contrib * n);
    return {
      finalBalance: round2(balance),
      totalContributed: round2(totalContributed),
      totalProfit: round2(balance - totalContributed),
      timeline,
    };
  },

  drawdownCalculator({ peakEquity, currentEquity }) {
    const peak = Number(peakEquity);
    const cur = Number(currentEquity);
    if (!(peak > 0) || cur < 0) throw new Error('Provide valid Peak and Current Equity.');
    const ddAmount = Math.max(0, peak - cur);
    const ddPct = (ddAmount / peak) * 100;
    const recoveryGainPct = cur > 0 ? ((peak - cur) / cur) * 100 : Infinity;
    return {
      drawdownAmount: round2(ddAmount),
      drawdownPct: round2(ddPct),
      requiredRecoveryPct: Number.isFinite(recoveryGainPct) ? round2(recoveryGainPct) : null,
    };
  },

  dailyRiskCalculator({ accountBalance, maxDailyLossPct, riskPerTradePct }) {
    const bal = Number(accountBalance);
    const dailyPct = Number(maxDailyLossPct);
    const tradePct = Number(riskPerTradePct);
    if (!(bal > 0) || !(dailyPct > 0) || !(tradePct > 0)) {
      throw new Error('All risk values must be positive.');
    }
    const maxDailyLossAmount = bal * (dailyPct / 100);
    const riskPerTradeAmount = bal * (tradePct / 100);
    const maxTradesBeforeStop = Math.floor(dailyPct / tradePct);
    return {
      maxDailyLossAmount: round2(maxDailyLossAmount),
      riskPerTradeAmount: round2(riskPerTradeAmount),
      maxConsecutiveLossesAllowed: maxTradesBeforeStop,
    };
  },

  fibonacciRetracement({ swingHigh, swingLow, trend = 'UP' }) {
    const high = Number(swingHigh);
    const low = Number(swingLow);
    if (!Number.isFinite(high) || !Number.isFinite(low) || high <= low) {
      throw new Error('Swing High must be strictly greater than Swing Low.');
    }
    const range = high - low;
    const ratios = [0.236, 0.382, 0.5, 0.618, 0.705, 0.786, 0.886];
    const levels = ratios.map(r => {
      const price = trend === 'DOWN' ? (low + range * r) : (high - range * r);
      return {
        ratio: r,
        label: r === 0.705 ? '70.5% (OTE Sweet Spot)' : `${round2(r * 100)}%`,
        price: round6(price),
      };
    });
    return {
      trend,
      range: round6(range),
      equilibrium: round6(low + range * 0.5),
      oteZone: `${round6(trend === 'DOWN' ? low + range * 0.618 : high - range * 0.786)} - ${round6(trend === 'DOWN' ? low + range * 0.786 : high - range * 0.618)}`,
      levels,
    };
  },

  pivotPoints({ high, low, close }) {
    const h = Number(high);
    const l = Number(low);
    const c = Number(close);
    if (!(h > 0) || !(l > 0) || !(c > 0) || h < l) {
      throw new Error('Provide valid High, Low, and Close values.');
    }
    const pp = (h + l + c) / 3;
    return {
      pp: round6(pp),
      r1: round6(2 * pp - l),
      r2: round6(pp + (h - l)),
      r3: round6(h + 2 * (pp - l)),
      s1: round6(2 * pp - h),
      s2: round6(pp - (h - l)),
      s3: round6(l - 2 * (h - pp)),
    };
  },

  movingAverageSummary({ valuesCsv }) {
    const nums = String(valuesCsv || '')
      .split(/[\s,;]+/)
      .map(Number)
      .filter(n => Number.isFinite(n) && n > 0);
    if (nums.length < 2) {
      throw new Error('Enter at least 2 positive price values separated by commas.');
    }
    const sma = nums.reduce((acc, v) => acc + v, 0) / nums.length;
    const k = 2 / (nums.length + 1);
    let ema = nums[0];
    for (let i = 1; i < nums.length; i++) {
      ema = nums[i] * k + ema * (1 - k);
    }
    return { count: nums.length, latest: round6(nums[nums.length - 1]), sma: round6(sma), ema: round6(ema) };
  },

  rsiHelper({ closesCsv }) {
    const nums = String(closesCsv || '')
      .split(/[\s,;]+/)
      .map(Number)
      .filter(n => Number.isFinite(n) && n > 0);
    if (nums.length < 3) {
      throw new Error('Enter at least 3 closing prices separated by commas.');
    }
    let gains = 0;
    let losses = 0;
    const changes = nums.length - 1;
    for (let i = 1; i < nums.length; i++) {
      const diff = nums[i] - nums[i - 1];
      if (diff >= 0) gains += diff;
      else losses += Math.abs(diff);
    }
    const avgGain = gains / changes;
    const avgLoss = losses / changes;
    const rsi = avgLoss === 0 ? (avgGain > 0 ? 100 : 50) : 100 - (100 / (1 + (avgGain / avgLoss)));
    const regime = rsi >= 70 ? 'Overbought (>=70)' : (rsi <= 30 ? 'Oversold (<=30)' : 'Neutral Range');
    return { periods: changes, rsi: round2(rsi), avgGain: round6(avgGain), avgLoss: round6(avgLoss), regime };
  },

  atrRiskGuide({ entryPrice, atrValue, multiplier = 1.5, direction = 'LONG' }) {
    const entry = Number(entryPrice);
    const atr = Number(atrValue);
    const mult = Number(multiplier);
    if (!(entry > 0) || !(atr > 0) || !(mult > 0)) {
      throw new Error('Provide positive Entry Price, ATR value, and Multiplier.');
    }
    const dist = atr * mult;
    const sl = direction === 'SHORT' ? (entry + dist) : (entry - dist);
    const tp2r = direction === 'SHORT' ? (entry - dist * 2) : (entry + dist * 2);
    return { stopDistance: round6(dist), suggestedStopLoss: round6(sl), twoRTarget: round6(tp2r) };
  },

  marketSessionsUtc(now = new Date()) {
    const mins = now.getUTCHours() * 60 + now.getUTCMinutes();
    const inWin = (startH, startM, endH, endM) => {
      const s = startH * 60 + startM;
      const e = endH * 60 + endM;
      return mins >= s && mins < e;
    };
    const sessions = [
      { name: 'Sydney', utc: '21:00 - 06:00 UTC', open: (mins >= 21 * 60 || mins < 6 * 60) },
      { name: 'Tokyo (Asian Range)', utc: '00:00 - 09:00 UTC', open: inWin(0, 0, 9, 0) },
      { name: 'Indian Equity (NSE/BSE)', utc: '03:45 - 10:00 UTC (09:15 - 15:30 IST)', open: inWin(3, 45, 10, 0) },
      { name: 'London (EU Open)', utc: '07:00 - 16:00 UTC', open: inWin(7, 0, 16, 0) },
      { name: 'New York (US Open)', utc: '12:00 - 21:00 UTC', open: inWin(12, 0, 21, 0) },
      { name: 'London / NY Killzone Overlap', utc: '12:00 - 16:00 UTC', open: inWin(12, 0, 16, 0) },
    ];
    return { utcIso: now.toISOString(), sessions };
  },
};

function round2(n) { return Math.round(n * 100) / 100; }
function round4(n) { return Math.round(n * 10000) / 10000; }
function round6(n) { return Math.round(n * 1000000) / 1000000; }

if (typeof module !== 'undefined' && module.exports) {
  module.exports = HVCalculators;
} else {
  window.HVCalculators = HVCalculators;
}
