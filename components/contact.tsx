"use client";

import React, { useState, useEffect } from 'react';
import { motion, type Variants } from 'framer-motion';
import { Phone, Mail, Clock, ExternalLink, MapPin, Check, Copy } from 'lucide-react';
import { FaWhatsapp } from 'react-icons/fa';
import Link from 'next/link';

// Interfaces para estruturação de dados
interface ContactItem {
  text: string;
  prefix?: string;
  href?: string; // Se tiver href, é um link (tel/mailto). Se não, é apenas texto.
  copyValue?: string; // Valor exato para copiar
}

interface ContactCardData {
  id: number;
  icon: React.ElementType;
  title: string;
  items: ContactItem[];
  action: {
    text: string;
    href: string;
    icon: React.ElementType;
    openInNewTab?: boolean;
    isPrimary?: boolean; // Novo campo para destaque
  };
}

// Função utilitária para verificar horário de funcionamento
// Retorna: 'open' | 'lunch' | 'closed'
const checkBusinessHours = (): 'open' | 'lunch' | 'closed' => {
  const now = new Date();
  const day = now.getDay(); // 0 = Domingo, 1 = Segunda, ..., 6 = Sábado
  const hour = now.getHours();
  const minute = now.getMinutes();
  const currentTime = hour * 60 + minute;

  // Horário: Seg-Sex, 08:00 às 18:00, com almoço das 11:30 às 13:00
  const openTime   = 8 * 60;       // 08:00
  const lunchStart = 11 * 60 + 30; // 11:30
  const lunchEnd   = 13 * 60;      // 13:00
  const closeTime  = 18 * 60;      // 18:00

  const isWeekDay = day >= 1 && day <= 5;

  if (!isWeekDay || currentTime < openTime || currentTime >= closeTime) {
    return 'closed';
  }

  if (currentTime >= lunchStart && currentTime < lunchEnd) {
    return 'lunch';
  }

  return 'open';
};

// Componente reutilizável para os cards
const ContactCard = ({ data, index }: { data: ContactCardData, index: number }) => {
  const { icon: Icon, title, items, action } = data;
  const [copiedIndex, setCopiedIndex] = useState<number | null>(null);

  const handleCopy = (text: string, index: number, e: React.MouseEvent) => {
    // Lógica para Desktop: Copiar e prevenir navegação se for link
    // Vamos assumir desktop se a largura da janela for > 768px (md)
    if (typeof window !== 'undefined' && window.innerWidth >= 768) {
      e.preventDefault();
      navigator.clipboard.writeText(text);
      setCopiedIndex(index);
      setTimeout(() => setCopiedIndex(null), 2000);
    }
    // Se for mobile, deixa o link funcionar (tel: ou mailto:)
  };

  return (
    <motion.div
      initial={{ opacity: 0, y: 20 }}
      whileInView={{ opacity: 1, y: 0 }}
      whileHover={{ y: -8 }}
      viewport={{ once: true, margin: "-50px" }}
      transition={{
        type: "spring",
        stiffness: 100,
        damping: 15,
        duration: 0.6,
        delay: index * 0.1
      }}
      className={`group relative overflow-hidden backdrop-blur-md border p-8 rounded-3xl transition-colors transition-shadow duration-500 h-full flex flex-col
        ${action.isPrimary
          ? 'bg-greenSup/10 border-greenSup/30 hover:bg-greenSup/20 hover:shadow-[0_0_50px_-10px_rgba(34,197,94,0.3)]'
          : 'bg-white/5 border-white/10 hover:bg-white/10 hover:shadow-[0_0_40px_-10px_rgba(34,197,94,0.1)]'
        }`}
    >
      <div className={`absolute inset-0 bg-gradient-to-br opacity-0 group-hover:opacity-100 transition-opacity duration-500
        ${action.isPrimary ? 'from-greenSup/20 via-transparent to-transparent' : 'from-greenSup/5 via-transparent to-transparent'}`}
      />

      <div className="relative z-10 flex flex-col items-center text-center h-full">
        <div className={`w-16 h-16 rounded-2xl flex items-center justify-center mb-6 transition-transform duration-500 border group-hover:scale-110
          ${action.isPrimary
            ? 'bg-greenSup text-white border-greenSup shadow-lg shadow-greenSup/20'
            : 'bg-greenSup/10 text-greenSup border-greenSup/20'
          }`}>
          <Icon size={32} />
        </div>

        <h3 className="text-2xl font-bold text-white mb-6 w-full">{title}</h3>

        <div className="space-y-4 text-gray-100 flex-grow font-medium w-full">
          {items.map((item, idx) => (
            item.href ? (
              <Link
                key={idx}
                href={item.href}
                onClick={(e) => handleCopy(item.copyValue || item.text, idx, e)}
                className="group/link relative flex flex-col md:flex-row items-center justify-center gap-2 hover:text-greenSup transition-colors p-3 rounded-lg hover:bg-white/5 w-full cursor-pointer"
                title="Clique para copiar (Desktop) ou ligar/enviar (Mobile)"
              >
                {/* Container flex para manter texto e ícone juntos centralizados e quebrando linha se precisar */}
                <div className="flex flex-wrap items-center justify-center gap-2 text-center w-full">
                  {item.prefix && <span className="font-medium text-gray-400">{item.prefix}:</span>}

                  <span className="text-white font-semibold break-all">{item.text}</span>

                  {/* Ícone de Copiar - Relativo ao texto */}
                  <div className="shrink-0 flex items-center justify-center text-greenSup/70 group-hover/link:text-greenSup transition-colors">
                    {copiedIndex === idx ? <Check size={18} /> : <Copy size={18} />}
                  </div>
                </div>

                {/* Feedback Visual de Cópia */}
                {copiedIndex === idx && (
                  <span className="absolute -top-3 right-4 bg-greenSup text-white text-xs py-1 px-2 rounded shadow-lg animate-fade-in-up whitespace-nowrap z-20 pointer-events-none">
                    Copiado!
                  </span>
                )}
              </Link>
            ) : (
              <div key={idx} className="flex flex-col items-center justify-center gap-1 p-2 rounded-lg bg-white/5 w-full border border-white/5">
                {item.prefix && <span className="text-sm text-greenSup font-bold uppercase tracking-wider">{item.prefix}</span>}
                <span className="text-white">{item.text}</span>
              </div>
            )
          ))}
        </div>

        <Link
          href={action.href}
          target={action.openInNewTab ? "_blank" : undefined}
          rel={action.openInNewTab ? "noopener noreferrer" : undefined}
          className={`mt-8 w-full py-4 px-6 rounded-xl font-bold transition-all duration-300 flex items-center justify-center gap-2 group/btn border
            ${action.isPrimary
              ? 'bg-greenSup text-white hover:bg-green-600 border-greenSup hover:border-green-600 shadow-lg shadow-greenSup/25 hover:shadow-greenSup/40 text-lg'
              : 'bg-white/5 hover:bg-greenSup text-greenSup hover:text-white border-white/10 hover:border-greenSup'
            }`}
        >
          {action.text}
          <action.icon size={action.isPrimary ? 20 : 18} className="group-hover/btn:translate-x-1 transition-transform" />
        </Link>
      </div>
    </motion.div>
  );
};

export default function ContactSection() {
  const [businessStatus, setBusinessStatus] = useState<'open' | 'lunch' | 'closed'>('closed');

  useEffect(() => {
    setBusinessStatus(checkBusinessHours());
    // Atualizar a cada minuto para garantir precisão
    const interval = setInterval(() => {
      setBusinessStatus(checkBusinessHours());
    }, 60000);
    return () => clearInterval(interval);
  }, []);

  const titleVariants: Variants = {
    hidden: { y: 50, opacity: 0, filter: "blur(4px)" },
    visible: {
      y: 0, opacity: 1, filter: "blur(0px)",
      transition: { type: "spring", stiffness: 70, damping: 20, duration: 0.7 }
    }
  };

  // Dados para cada card
  const contactCards: ContactCardData[] = [
    {
      id: 1,
      icon: Phone,
      title: "Telefones",
      items: [
        { text: "(16) 3114-2158", href: "tel:1631142158", copyValue: "(16) 3114-2158" },
        { text: "(16) 99146-6550", href: "tel:16991466550", copyValue: "(16) 99146-6550" },
        { prefix: "SAC", text: "(16) 99437-6603", href: "tel:16994376603", copyValue: "(16) 99437-6603" }
      ],
      action: {
        text: "Falar no WhatsApp",
        href: "https://api.whatsapp.com/send?phone=5516991466550&text=Ol%C3%A1.%20Estava%20navegando%20pelo%20site%20da%20Suprema%20Anal%C3%ADtica%20e%20gostaria%20de%20atendimento.",
        icon: FaWhatsapp,
        openInNewTab: true,
        isPrimary: true // Destaque total
      }
    },
    {
      id: 2,
      icon: Mail,
      title: "E-mails",
      items: [
        { text: "vendas2@supremaanalitica.com.br", href: "mailto:vendas2@supremaanalitica.com.br", copyValue: "vendas2@supremaanalitica.com.br" },
        { text: "sac@supremaanalitica.com.br", href: "mailto:sac@supremaanalitica.com.br", copyValue: "sac@supremaanalitica.com.br" }
      ],
      action: {
        text: "Enviar E-mail",
        href: "mailto:vendas2@supremaanalitica.com.br",
        icon: ExternalLink
      }
    },
    {
      id: 3,
      icon: Clock,
      title: "Horário de Funcionamento",
      items: [
        { prefix: "Segunda a Sexta", text: "" },
        { prefix: "", text: "08:00 às 11:30" },
        { prefix: "", text: "13:00 às 18:00" }
      ],
      action: {
        text: "Ver Localização",
        href: "https://maps.app.goo.gl/vmSk3RHwH4WKenSe7",
        icon: MapPin
      }
    }
  ];

  return (
    <section id="contato" className="container py-20 md:py-24 px-6 md:px-12 relative">
      {/* Decorative Background Elements */}
      <div className="absolute top-0 left-1/4 w-96 h-96 bg-greenSup/10 rounded-full blur-3xl -z-10 mix-blend-screen" />
      <div className="absolute bottom-0 right-1/4 w-96 h-96 bg-blue-500/10 rounded-full blur-3xl -z-10 mix-blend-screen" />

      <div className="container mx-auto">
        <motion.div
          initial={{ opacity: 0, y: 30 }}
          whileInView={{ opacity: 1, y: 0 }}
          viewport={{ once: true, amount: 0.5 }}
          transition={{ duration: 0.8 }}
          className="mb-16"
        >
          <div className="flex flex-col md:flex-row md:items-end justify-between gap-6">
            <div>
              <motion.h2 variants={titleVariants} className="text-4xl md:text-5xl font-bold text-white mb-6">
                Entre em <span className="text-greenSup">Contato</span>
              </motion.h2>
              <motion.div
                initial={{ width: 0 }}
                whileInView={{ width: 80 }}
                transition={{ duration: 0.8, delay: 0.5 }}
                className="h-1 bg-greenSup rounded-full mb-6"
              />
              <motion.p variants={titleVariants} className="text-gray-300 max-w-2xl text-lg leading-relaxed">
                Fale com nossos especialistas e garanta a qualidade das suas análises hoje mesmo.
              </motion.p>
            </div>

            {/* Business Hours Badge */}
            <div className="flex items-center gap-3 bg-white/5 border border-white/10 px-4 py-2 rounded-full backdrop-blur-sm">
              <div className={`w-3 h-3 rounded-full ${
                businessStatus === 'open'  ? 'bg-green-500 animate-pulse' :
                businessStatus === 'lunch' ? 'bg-yellow-400' :
                                            'bg-red-500'
              }`} />
              <span className={`font-semibold ${
                businessStatus === 'open'  ? 'text-green-400' :
                businessStatus === 'lunch' ? 'text-yellow-300' :
                                            'text-red-400'
              }`}>
                {businessStatus === 'open'  ? 'Aberto Agora' :
                 businessStatus === 'lunch' ? 'Horário de Almoço' :
                                             'Fechado'}
              </span>
            </div>
          </div>
        </motion.div>

        <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
          {contactCards.map((card, index: number) => (
            <ContactCard
              key={card.id}
              data={card}
              index={index}
            />
          ))}
        </div>
      </div>
    </section>
  );
}