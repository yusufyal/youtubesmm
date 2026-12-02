'use client';

import Link from 'next/link';
import { motion } from 'framer-motion';
import { Play, Mail, ArrowRight } from 'lucide-react';

const footerLinks = {
  services: [
    { name: 'Buy YouTube Views', href: '/services/youtube-views', title: 'Buy YouTube Views' },
    { name: 'Buy YouTube Subscribers', href: '/services/youtube-subscribers', title: 'Buy YouTube Subscribers' },
    { name: 'Buy YouTube Watch Time', href: '/services/youtube-watch-time', title: 'Buy YouTube Watch Time' },
    { name: 'Buy YouTube Likes', href: '/services/youtube-likes', title: 'Buy YouTube Likes' },
    { name: 'Buy YouTube Comments', href: '/services/youtube-comments', title: 'Buy YouTube Comments' },
  ],
  company: [
    { name: 'About Us', href: '/about', title: 'About Us' },
    { name: 'Blog', href: '/blog', title: 'Blog' },
    { name: 'Contact', href: '/contact', title: 'Contact' },
    { name: 'FAQ', href: '/faq', title: 'FAQ' },
    { name: 'Sitemap', href: '/sitemap', title: 'Sitemap' },
  ],
  legal: [
    { name: 'Terms of Service', href: '/terms-of-service', title: 'Terms of Service' },
    { name: 'Privacy Policy', href: '/privacy-policy', title: 'Privacy Policy' },
    { name: 'Refund Policy', href: '/refund-policy', title: 'Refund Policy' },
  ],
};

// Add Grow Media Fans social profiles here once the accounts exist.
const socialLinks: { name: string; href: string; icon: React.ReactNode }[] = [];

export function Footer() {
  return (
    <footer className="relative bg-white dark:bg-[#0a0a0f] border-t border-gray-200 dark:border-white/5">
      {/* Gradient separator */}
      <div className="absolute top-0 left-0 right-0 h-px bg-gradient-to-r from-transparent via-neon-pink/50 to-transparent" />

      <div className="container px-4 py-16">
        <div className="grid gap-12 lg:grid-cols-5">
          {/* Brand & Newsletter */}
          <div className="lg:col-span-2 space-y-6">
            <Link href="/" className="flex items-center gap-3 group">
              <motion.div
                className="relative flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-neon-pink to-neon-purple shadow-glow-sm"
                whileHover={{ scale: 1.05, rotate: 5 }}
              >
                <Play className="h-5 w-5 text-white fill-white" />
              </motion.div>
              <span className="text-xl font-bold text-gray-900 dark:text-white">
                Grow<span className="text-gradient">mediafans</span>
              </span>
            </Link>
            <p className="text-gray-600 dark:text-gray-400 max-w-sm">
              Premium YouTube growth services. Fast delivery, real results, and
              24/7 support to help your channel reach its full potential.
            </p>

            {/* Newsletter */}
            <div className="pt-4">
              <h4 className="text-sm font-semibold text-gray-900 dark:text-white mb-3">
                Subscribe to our newsletter
              </h4>
              <div className="flex gap-2">
                <div className="relative flex-grow">
                  <Mail className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
                  <input
                    type="email"
                    placeholder="Enter your email"
                    className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-white dark:bg-white/5 border border-gray-200 dark:border-white/10 text-gray-900 dark:text-white placeholder:text-gray-400 text-sm focus:outline-none focus:border-neon-pink/50 focus:ring-2 focus:ring-neon-pink/10 transition-all"
                  />
                </div>
                <motion.button
                  className="px-4 py-2.5 rounded-xl bg-gradient-to-r from-neon-pink to-neon-purple text-white font-medium text-sm flex items-center gap-1 shadow-glow-sm"
                  whileHover={{ scale: 1.02 }}
                  whileTap={{ scale: 0.98 }}
                >
                  <ArrowRight className="w-4 h-4" />
                </motion.button>
              </div>
            </div>

            {/* Social Links */}
            <div className="flex gap-3 pt-2">
              {socialLinks.map((social) => (
                <motion.a
                  key={social.name}
                  href={social.href}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="w-10 h-10 rounded-xl bg-white dark:bg-white/5 border border-gray-200 dark:border-white/10 flex items-center justify-center text-gray-500 dark:text-gray-400 hover:text-neon-pink hover:border-neon-pink/30 hover:shadow-md dark:hover:shadow-neon transition-all duration-300"
                  whileHover={{ scale: 1.1, y: -2 }}
                  whileTap={{ scale: 0.95 }}
                >
                  <span className="sr-only">{social.name}</span>
                  {social.icon}
                </motion.a>
              ))}
            </div>
          </div>

          {/* Services */}
          <div>
            <h3 className="text-sm font-semibold text-gray-900 dark:text-white mb-4">Services</h3>
            <ul className="space-y-3">
              {footerLinks.services.map((link) => (
                <li key={link.name}>
                  <Link
                    href={link.href}
                    className="text-sm text-gray-600 dark:text-gray-400 hover:text-neon-pink transition-colors inline-flex items-center gap-1 group"
                  >
                    <span className="w-0 h-0.5 bg-neon-pink group-hover:w-2 transition-all duration-300" />
                    {link.name}
                  </Link>
                </li>
              ))}
            </ul>
          </div>

          {/* Company */}
          <div>
            <h3 className="text-sm font-semibold text-gray-900 dark:text-white mb-4">Company</h3>
            <ul className="space-y-3">
              {footerLinks.company.map((link) => (
                <li key={link.name}>
                  <Link
                    href={link.href}
                    className="text-sm text-gray-600 dark:text-gray-400 hover:text-neon-pink transition-colors inline-flex items-center gap-1 group"
                  >
                    <span className="w-0 h-0.5 bg-neon-pink group-hover:w-2 transition-all duration-300" />
                    {link.name}
                  </Link>
                </li>
              ))}
            </ul>
          </div>

          {/* Legal */}
          <div>
            <h3 className="text-sm font-semibold text-gray-900 dark:text-white mb-4">Legal</h3>
            <ul className="space-y-3">
              {footerLinks.legal.map((link) => (
                <li key={link.name}>
                  <Link
                    href={link.href}
                    className="text-sm text-gray-600 dark:text-gray-400 hover:text-neon-pink transition-colors inline-flex items-center gap-1 group"
                  >
                    <span className="w-0 h-0.5 bg-neon-pink group-hover:w-2 transition-all duration-300" />
                    {link.name}
                  </Link>
                </li>
              ))}
            </ul>
          </div>
        </div>

        {/* Bottom */}
        <div className="mt-12 pt-8 border-t border-gray-200 dark:border-white/5">
          <div className="flex flex-col md:flex-row items-center justify-between gap-4">
            <p className="text-sm text-gray-500 dark:text-gray-500">
              &copy; {new Date().getFullYear()} Growmediafans. All rights reserved.
            </p>
            <div className="flex items-center gap-6 text-sm text-gray-500 dark:text-gray-500">
              <span className="flex items-center gap-2">
                <span className="w-2 h-2 rounded-full bg-green-500 animate-pulse" />
                All systems operational
              </span>
            </div>
          </div>
        </div>
      </div>
    </footer>
  );
}
