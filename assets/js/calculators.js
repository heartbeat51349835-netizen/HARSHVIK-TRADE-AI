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
};

function round2(n) { return Math.round(n * 100) / 100; }
function round4(n) { return Math.round(n * 10000) / 10000; }
function round6(n) { return Math.round(n * 1000000) / 1000000; }

if (typeof module !== 'undefined' && module.exports) {
  module.exports = HVCalculators;
} else {
  window.HVCalculators = HVCalculators;
}
